import assert from "node:assert/strict";
import test from "node:test";
import { performOcr } from "../ocr/run_ocr.mjs";

const proxyUrl = "https://enrollment.example/api/gemini-ocr-proxy";
const proxySecret = "fixture-server-to-server-secret-0123456789";
const imageUrl =
  "https://project-ref.supabase.co/storage/v1/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg?token=short-lived-private-token";
const apiKey = "render-gemini-key-must-not-be-used";
const model = "gemini-3.1-flash-lite";
const extracted = {
  image_readable: true,
  recognized_text: "Fictional report card\nGeneral Average: 90",
  first_name: "Sample",
  middle_name: null,
  last_name: "Learner",
  suffix: null,
  lrn: null,
  average_grade: "90",
};

function proxySuccess(value = extracted) {
  return new Response(JSON.stringify({
    candidates: [{
      content: { parts: [{ text: JSON.stringify(value) }] },
      finishReason: "STOP",
    }],
  }), { status: 200 });
}

test("sends only an authenticated signed image reference and returns the OCR contract", async () => {
  let request;
  const result = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    apiKey,
    model,
    fetchImplementation: async (url, options) => {
      request = { url, options };
      return proxySuccess();
    },
  });

  assert.equal(result.success, true);
  assert.deepEqual(result.pages, [{ text: extracted.recognized_text }]);
  assert.equal(result.text, extracted.recognized_text);
  assert.deepEqual(result.structured_data, {
    first_name: "Sample",
    middle_name: null,
    last_name: "Learner",
    suffix: null,
    lrn: null,
    average_grade: "90",
  });
  assert.equal(request.url, proxyUrl);
  assert.equal(request.options.method, "POST");
  assert.equal(request.options.headers.authorization, `Bearer ${proxySecret}`);
  assert.deepEqual(JSON.parse(request.options.body), { image_url: imageUrl, model });
  assert.equal(request.options.body.includes(apiKey), false);
  assert.equal(JSON.stringify(result).includes(proxySecret), false);
  assert.equal(JSON.stringify(result).includes(imageUrl), false);
});

test("preserves safe provider diagnostics from the authenticated Vercel proxy", async () => {
  const rawDetails = `private ${apiKey} student name Jamie Sample ${imageUrl}`;
  const result = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    model,
    fetchImplementation: async () => new Response(JSON.stringify({
      success: false,
      http_status: 400,
      error_category: "invalid_request",
      timeout_kind: null,
      provider_code: 400,
      provider_status: "FAILED_PRECONDITION",
      provider_reason: "unsupported_location",
      provider_message: rawDetails,
      details: rawDetails,
    }), { status: 400 }),
  });

  assert.equal(result.success, false);
  assert.equal(result.error_category, "invalid_request");
  assert.equal(result.http_status, 400);
  assert.equal(result.provider_code, 400);
  assert.equal(result.provider_status, "FAILED_PRECONDITION");
  assert.equal(result.provider_reason, "unsupported_location");
  assert.equal(Object.hasOwn(result, "provider_message"), false);
  for (const sensitiveValue of [proxySecret, apiKey, imageUrl, rawDetails]) {
    assert.equal(JSON.stringify(result).includes(sensitiveValue), false);
  }
});

test("classifies a Vercel 504 timeout as an upstream timeout", async () => {
  const result = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    model,
    fetchImplementation: async () => new Response(JSON.stringify({
      success: false,
      http_status: 504,
      error_category: "upstream_timeout",
      timeout_kind: "request_timeout",
    }), { status: 504 }),
  });

  assert.equal(result.success, false);
  assert.equal(result.error_category, "upstream_timeout");
  assert.equal(result.http_status, 504);
  assert.equal(result.timeout_kind, "request_timeout");
  assert.notEqual(result.error_category, "invalid_provider_response");
});

test("preserves safe proxy configuration errors for Render diagnostics", async () => {
  const result = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    model,
    fetchImplementation: async () => new Response(JSON.stringify({
      success: false,
      http_status: 503,
      error_category: "configuration_error",
      error_message: "SUPABASE_URL_MISSING",
    }), { status: 503 }),
  });

  assert.equal(result.success, false);
  assert.equal(result.error_category, "configuration_error");
  assert.equal(result.http_status, 503);
  assert.equal(result.proxy_error_message, "SUPABASE_URL_MISSING");
  assert.equal(JSON.stringify(result).includes(proxySecret), false);
  assert.equal(JSON.stringify(result).includes(imageUrl), false);
});

test("uses a 65-second default timeout for the proxy request", async () => {
  const originalSetTimeout = globalThis.setTimeout;
  const originalClearTimeout = globalThis.clearTimeout;
  let observedTimeout;
  globalThis.setTimeout = (_callback, timeout) => {
    observedTimeout = timeout;
    return 17;
  };
  globalThis.clearTimeout = () => {};

  try {
    const result = await performOcr({
      proxyUrl,
      proxySecret,
      imageUrl,
      model,
      fetchImplementation: async () => proxySuccess(),
    });
    assert.equal(result.success, true);
    assert.equal(observedTimeout, 65_000);
  } finally {
    globalThis.setTimeout = originalSetTimeout;
    globalThis.clearTimeout = originalClearTimeout;
  }
});

test("rejects malformed proxy URLs, signed references, and response contracts", async () => {
  let fetchCalled = false;
  const invalidConfig = await performOcr({
    proxyUrl: "http://enrollment.example/api/gemini-ocr-proxy",
    proxySecret,
    imageUrl,
    fetchImplementation: async () => {
      fetchCalled = true;
      return proxySuccess();
    },
  });
  const invalidReference = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl: "https://attacker.example/image.jpg",
    model,
    fetchImplementation: async () => {
      fetchCalled = true;
      return proxySuccess();
    },
  });
  const invalidResponse = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    model,
    fetchImplementation: async () => new Response(JSON.stringify({ candidates: [] }), {
      status: 200,
    }),
  });

  assert.equal(invalidConfig.error_category, "invalid_request");
  assert.equal(invalidReference.error_category, "invalid_request");
  assert.equal(fetchCalled, false);
  assert.equal(invalidResponse.error_category, "invalid_provider_response");
});

test("times out the server-to-server request without leaking its URL or secret", async () => {
  const result = await performOcr({
    proxyUrl,
    proxySecret,
    imageUrl,
    model,
    timeoutMs: 10,
    fetchImplementation: async (_url, options) => new Promise((_resolve, reject) => {
      options.signal.addEventListener(
        "abort",
        () => reject(new Error(`private ${proxySecret} ${imageUrl}`)),
        { once: true },
      );
    }),
  });

  assert.equal(result.success, false);
  assert.equal(result.error_category, "upstream_timeout");
  assert.equal(result.timeout_kind, "request_timeout");
  assert.equal(JSON.stringify(result).includes(proxySecret), false);
  assert.equal(JSON.stringify(result).includes(imageUrl), false);
});
