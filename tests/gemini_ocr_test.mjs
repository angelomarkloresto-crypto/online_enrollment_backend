import assert from "node:assert/strict";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";
import { performOcr } from "../ocr/run_ocr.mjs";

const imageBytes = Buffer.from([0xff, 0xd8, 0xff, 0x00, 0x01]);
const extracted = {
  image_readable: true,
  recognized_text: "Learner Reference Number: 123456789012\nGeneral Average: 89",
  first_name: "Ana",
  middle_name: null,
  last_name: "Santos",
  suffix: null,
  lrn: "123456789012",
  average_grade: "89"
};

async function withImage(extension, bytes, callback) {
  const directory = mkdtempSync(path.join(tmpdir(), "gemini-ocr-test-"));
  const imagePath = path.join(directory, `report${extension}`);
  writeFileSync(imagePath, bytes);
  try {
    return await callback(imagePath);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

function providerResponse(value) {
  return new Response(JSON.stringify({
    candidates: [{
      content: { parts: [{ text: JSON.stringify(value) }] },
      finishReason: "STOP"
    }]
  }), {
    status: 200,
    headers: { "content-type": "application/json" }
  });
}

test("sends a validated JPEG inline to Gemini and returns the OCR bridge contract", async () => {
  const apiKey = "fixture-secret-key";
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let request;
    const result = await performOcr({
      imagePath,
      apiKey,
      model: "gemini-3.1-flash-lite",
      fetchImplementation: async (url, init) => {
        request = { url, init };
        return providerResponse(extracted);
      }
    });

    assert.equal(result.success, true);
    assert.equal(result.text, extracted.recognized_text);
    assert.deepEqual(result.pages, [{ text: extracted.recognized_text }]);
    assert.deepEqual(result.structured_data, {
      first_name: "Ana",
      middle_name: null,
      last_name: "Santos",
      suffix: null,
      lrn: "123456789012",
      average_grade: "89"
    });
    assert.equal(
      request.url,
      "https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-lite:generateContent"
    );
    assert.equal(request.url.includes(apiKey), false);
    assert.equal(request.init.body.includes(apiKey), false);
    assert.equal(request.init.method, "POST");
    assert.equal(request.init.headers["x-goog-api-key"], apiKey);

    const body = JSON.parse(request.init.body);
    const imagePart = body.contents[0].parts[1].inlineData;
    assert.equal(imagePart.mimeType, "image/jpeg");
    assert.deepEqual(Buffer.from(imagePart.data, "base64"), imageBytes);
    assert.equal(body.generationConfig.responseMimeType, "application/json");
    assert.equal(body.generationConfig.responseSchema.properties.lrn.nullable, true);
    assert.equal(
      body.generationConfig.responseSchema.required.includes("average_grade"),
      true
    );
  });
});

test("keeps the direct Gemini request timeout at 300 seconds", async () => {
  const originalSetTimeout = globalThis.setTimeout;
  const originalClearTimeout = globalThis.clearTimeout;
  let observedTimeout;
  globalThis.setTimeout = (_callback, timeout) => {
    observedTimeout = timeout;
    return 23;
  };
  globalThis.clearTimeout = () => {};

  try {
    await withImage(".jpg", imageBytes, async (imagePath) => {
      const result = await performOcr({
        imagePath,
        apiKey: "fixture-key",
        fetchImplementation: async () => providerResponse(extracted),
      });
      assert.equal(result.success, true);
      assert.equal(observedTimeout, 300_000);
    });
  } finally {
    globalThis.setTimeout = originalSetTimeout;
    globalThis.clearTimeout = originalClearTimeout;
  }
});

test("accepts readable images with absent fields returned as null", async () => {
  const response = {
    ...extracted,
    first_name: null,
    middle_name: null,
    last_name: null,
    suffix: null,
    lrn: null,
    average_grade: null
  };
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => providerResponse(response)
    });

    assert.equal(result.success, true);
    assert.deepEqual(result.structured_data, {
      first_name: null,
      middle_name: null,
      last_name: null,
      suffix: null,
      lrn: null,
      average_grade: null
    });
  });
});

test("rejects malformed structured JSON", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => new Response(JSON.stringify({
        candidates: [{ content: { parts: [{ text: "{not-json" }] } }]
      }))
    });
    assert.equal(result.success, false);
    assert.equal(result.error_category, "invalid_provider_response");
  });
});

test("keeps Gemini HTTP 400 diagnostics structured and excludes provider text", async () => {
  const apiKey = "fixture-secret-key";
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let requestPrompt = "";
    let imageData = "";
    const rawProviderMessage = [
      "Invalid request.",
      "student name: Jamie Q Sample",
      "report card text: Grade 8, General Average 91.25",
      "LRN=123456789012",
      "phone=+639171234567",
      "email=student@example.test",
      `key=${apiKey}`,
      "Bearer fixture-token"
    ].join("; ");
    const result = await performOcr({
      imagePath,
      apiKey,
      fetchImplementation: async (_url, init) => {
        const requestBody = JSON.parse(init.body);
        requestPrompt = requestBody.contents[0].parts[0].text;
        imageData = requestBody.contents[0].parts[1].inlineData.data;
        return new Response(JSON.stringify({
          error: {
            code: 400,
            status: "INVALID_ARGUMENT",
            message: `${rawProviderMessage}; prompt=${requestPrompt}; image=${imageData}`,
            details: [{ privateValue: "must not be copied" }]
          }
        }), { status: 400 });
      }
    });

    assert.equal(result.success, false);
    assert.equal(result.error_category, "invalid_request");
    assert.equal(result.http_status, 400);
    assert.equal(result.provider_code, 400);
    assert.equal(result.provider_status, "INVALID_ARGUMENT");
    assert.equal(result.provider_reason, null);
    assert.equal(Object.hasOwn(result, "provider_message"), false);
    for (const sensitiveValue of [
      apiKey,
      rawProviderMessage,
      requestPrompt,
      imageData,
      "fixture-token",
      "Jamie Q Sample",
      "Grade 8, General Average 91.25",
      "123456789012",
      "+639171234567",
      "student@example.test",
      "must not be copied"
    ]) {
      assert.equal(JSON.stringify(result).includes(sensitiveValue), false);
    }
  });
});

test("classifies only allowlisted Gemini precondition reasons", async () => {
  const apiKey = "fixture-secret-key";
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let requestPrompt = "";
    let imageData = "";
    const privateMessage = [
      "Precondition failed.",
      "student name: Jamie Q Sample",
      "report card: General Average 91.25",
      "LRN=123456789012",
      "phone=+639171234567",
      "email=student@example.test",
      `API key=${apiKey}`,
      "Bearer fixture-token"
    ].join("; ");
    const fixtures = [
      {
        message: "User location is not supported for the API use.",
        expectedReason: "unsupported_location"
      },
      {
        message: "  USER   LOCATION IS NOT SUPPORTED FOR THE API USE!  ",
        expectedReason: "unsupported_location"
      },
      {
        message: "Billing must be enabled for this project.",
        expectedReason: "precondition_unclassified"
      },
      {
        message: "Project billing eligibility is unavailable.",
        expectedReason: "precondition_unclassified"
      },
      {
        message: privateMessage,
        expectedReason: "precondition_unclassified"
      }
    ];

    for (const fixture of fixtures) {
      const result = await performOcr({
        imagePath,
        apiKey,
        fetchImplementation: async (_url, init) => {
          const requestBody = JSON.parse(init.body);
          requestPrompt = requestBody.contents[0].parts[0].text;
          imageData = requestBody.contents[0].parts[1].inlineData.data;
          return new Response(JSON.stringify({
            error: {
              code: 400,
              status: "FAILED_PRECONDITION",
              message: fixture.message
            }
          }), { status: 400 });
        }
      });

      assert.equal(result.success, false);
      assert.equal(result.error_category, "invalid_request");
      assert.equal(result.provider_status, "FAILED_PRECONDITION");
      assert.equal(result.provider_reason, fixture.expectedReason);
      assert.equal(Object.hasOwn(result, "provider_message"), false);
      for (const sensitiveValue of [
        apiKey,
        fixture.message,
        requestPrompt,
        imageData,
        "Jamie Q Sample",
        "General Average 91.25",
        "123456789012",
        "+639171234567",
        "student@example.test",
        "fixture-token"
      ]) {
        assert.equal(JSON.stringify(result).includes(sensitiveValue), false);
      }
    }
  });
});

test("classifies malformed Gemini HTTP error JSON without exposing its body", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => new Response(
        "private malformed provider response",
        { status: 400 }
      )
    });

    assert.equal(result.success, false);
    assert.equal(result.error_category, "invalid_request");
    assert.equal(result.http_status, 400);
    assert.equal(result.provider_code, null);
    assert.equal(result.provider_status, null);
    assert.equal(result.provider_reason, null);
    assert.equal(Object.hasOwn(result, "provider_message"), false);
    assert.equal(JSON.stringify(result).includes("private malformed provider response"), false);
  });
});

test("discards unrecognized provider status values", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => new Response(JSON.stringify({
        error: {
          code: 400,
          status: "JAMIE_Q_SAMPLE",
          message: "private report-card content"
        }
      }), { status: 400 })
    });

    assert.equal(result.provider_code, 400);
    assert.equal(result.provider_status, null);
    assert.equal(result.provider_reason, null);
    assert.equal(Object.hasOwn(result, "provider_message"), false);
    assert.equal(JSON.stringify(result).includes("JAMIE_Q_SAMPLE"), false);
    assert.equal(JSON.stringify(result).includes("private report-card content"), false);
  });
});

test("classifies invalid Gemini credentials without exposing provider details", async () => {
  for (const status of [401, 403]) {
    await withImage(".jpg", imageBytes, async (imagePath) => {
      let attempts = 0;
      const result = await performOcr({
        imagePath,
        apiKey: "fixture-key",
        fetchImplementation: async () => {
          attempts += 1;
          return new Response("private provider body", { status });
        }
      });
      assert.equal(result.error_category, "authentication_error");
      assert.equal(result.http_status, status);
      assert.equal(attempts, 1);
      assert.equal(JSON.stringify(result).includes("private provider body"), false);
    });
  }
});

test("classifies quota and rate-limit responses without retrying", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let attempts = 0;
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => {
        attempts += 1;
        return new Response(JSON.stringify({
          error: {
            code: 429,
            status: "RESOURCE_EXHAUSTED",
            message: "Quota exceeded."
          }
        }), { status: 429 });
      }
    });
    assert.equal(result.error_category, "rate_limited");
    assert.equal(result.http_status, 429);
    assert.equal(result.provider_code, 429);
    assert.equal(result.provider_status, "RESOURCE_EXHAUSTED");
    assert.equal(Object.hasOwn(result, "provider_message"), false);
    assert.equal(attempts, 1);
  });
});

test("classifies provider timeouts and server errors", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let attempts = 0;
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      timeoutMs: 5,
      fetchImplementation: (_url, { signal }) => new Promise((_resolve, reject) => {
        attempts += 1;
        signal.addEventListener("abort", () => reject(signal.reason), { once: true });
      })
    });
    assert.equal(result.error_category, "upstream_timeout");
    assert.equal(result.timeout_kind, "request_timeout");
    assert.equal(attempts, 1);
  });

  for (const status of [500, 503]) {
    await withImage(".jpg", imageBytes, async (imagePath) => {
      const result = await performOcr({
        imagePath,
        apiKey: "fixture-key",
        fetchImplementation: async () => new Response(JSON.stringify({
          error: {
            code: status,
            status: "INTERNAL",
            message: "Provider unavailable."
          }
        }), { status })
      });
      assert.equal(result.error_category, "provider_error");
      assert.equal(result.http_status, status);
      assert.equal(result.provider_code, status);
      assert.equal(result.provider_status, "INTERNAL");
      assert.equal(Object.hasOwn(result, "provider_message"), false);
    });
  }
});

test("classifies connection failures without provider diagnostics", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => {
        throw new TypeError("fetch failed");
      }
    });

    assert.equal(result.success, false);
    assert.equal(result.error_category, "network_error");
    assert.equal(result.http_status, null);
    assert.equal(result.provider_code, null);
    assert.equal(result.provider_status, null);
    assert.equal(Object.hasOwn(result, "provider_message"), false);
  });
});

test("rejects missing API keys and empty provider responses", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    let calls = 0;
    const missingKey = await performOcr({
      imagePath,
      apiKey: "",
      fetchImplementation: async () => {
        calls += 1;
        return providerResponse(extracted);
      }
    });
    assert.equal(missingKey.error_category, "api_key_missing");
    assert.equal(calls, 0);

    const empty = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => new Response(JSON.stringify({ candidates: [] }))
    });
    assert.equal(empty.error_category, "invalid_provider_response");
  });
});

test("rejects unreadable images instead of reporting HTTP success as OCR success", async () => {
  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => providerResponse({
        ...extracted,
        image_readable: false,
        recognized_text: null,
        first_name: null,
        middle_name: null,
        last_name: null,
        suffix: null,
        lrn: null,
        average_grade: null
      })
    });
    assert.equal(result.success, false);
    assert.equal(result.error_category, "invalid_ocr_result");
  });
});

test("accepts PNG MIME and rejects unsupported, mismatched, and oversized images", async () => {
  const pngBytes = Buffer.from([
    0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a, 0x00
  ]);
  await withImage(".png", pngBytes, async (imagePath) => {
    let mimeType;
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async (_url, init) => {
        mimeType = JSON.parse(init.body).contents[0].parts[1].inlineData.mimeType;
        return providerResponse(extracted);
      }
    });
    assert.equal(result.success, true);
    assert.equal(mimeType, "image/png");
  });

  await withImage(".gif", Buffer.from("GIF89a"), async (imagePath) => {
    let calls = 0;
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => {
        calls += 1;
        return providerResponse(extracted);
      }
    });
    assert.equal(result.error_category, "unsupported_image_format");
    assert.equal(calls, 0);
  });

  await withImage(".jpg", Buffer.alloc(10 * 1024 * 1024 + 1, 0xff), async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => assert.fail("Oversized images must not be sent.")
    });
    assert.equal(result.error_category, "invalid_request");
  });
});
