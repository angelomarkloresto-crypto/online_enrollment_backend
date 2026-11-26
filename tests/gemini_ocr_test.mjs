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
        return new Response("quota details", { status: 429 });
      }
    });
    assert.equal(result.error_category, "rate_limited");
    assert.equal(result.http_status, 429);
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

  await withImage(".jpg", imageBytes, async (imagePath) => {
    const result = await performOcr({
      imagePath,
      apiKey: "fixture-key",
      fetchImplementation: async () => new Response("", { status: 503 })
    });
    assert.equal(result.error_category, "provider_error");
    assert.equal(result.http_status, 503);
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
