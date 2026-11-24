import assert from "node:assert/strict";
import { createRequire } from "node:module";
import test from "node:test";
import {
  classifyPaddleOcrFailure,
  createPaddleOcrFetchTracker,
} from "../ocr/paddleocr_diagnostics.mjs";

const require = createRequire(new URL("../ocr/package.json", import.meta.url));
const { PaddleOCRClient } = require("@paddleocr/api-sdk");

test("classifies authentication responses by exact status", () => {
  for (const status of [401, 403]) {
    assert.deepEqual(
      classifyPaddleOcrFailure(
        { name: "AuthError" },
        { httpStatus: status },
      ),
      {
        category: "authentication_error",
        httpStatus: status,
        providerCode: null,
        networkCode: null,
      },
    );
  }
});

test("classifies invalid requests, rate limits, and provider 5xx responses", () => {
  for (const status of [400, 422]) {
    assert.equal(
      classifyPaddleOcrFailure({}, { httpStatus: status }).category,
      "invalid_request",
    );
  }
  assert.equal(
    classifyPaddleOcrFailure({}, { httpStatus: 429 }).category,
    "rate_limited",
  );
  for (const status of [500, 503, 504]) {
    assert.equal(
      classifyPaddleOcrFailure({}, { httpStatus: status }).category,
      "provider_error",
    );
  }
});

test("classifies SDK and network timeouts separately from network failures", () => {
  assert.equal(
    classifyPaddleOcrFailure({ name: "RequestTimeoutError" }).category,
    "upstream_timeout",
  );
  assert.equal(
    classifyPaddleOcrFailure(
      { name: "NetworkError" },
      { networkCode: "ETIMEDOUT" },
    ).category,
    "upstream_timeout",
  );
  assert.equal(
    classifyPaddleOcrFailure(
      { name: "NetworkError" },
      { networkCode: "UND_ERR_CONNECT_TIMEOUT" },
    ).category,
    "upstream_timeout",
  );
  assert.equal(
    classifyPaddleOcrFailure(
      { name: "NetworkError" },
      { networkCode: "ENOTFOUND" },
    ).category,
    "network_error",
  );
});

test("captures only safe status and numeric provider codes from HTTP responses", async () => {
  const secret = "never-log-this-token-or-provider-body";
  const tracker = createPaddleOcrFetchTracker(async () =>
    new Response(
      JSON.stringify({
        code: 12004,
        message: `provider detail contains ${secret}`,
      }),
      {
        status: 403,
        headers: { "content-type": "application/json" },
      },
    ),
  );

  await tracker.fetch("https://provider.invalid");
  const classified = classifyPaddleOcrFailure(
    { name: "AuthError" },
    tracker.diagnostics,
  );

  assert.deepEqual(tracker.diagnostics, {
    httpStatus: 403,
    providerCode: 12004,
    networkCode: null,
  });
  assert.equal(classified.category, "authentication_error");
  assert.equal(JSON.stringify(classified).includes(secret), false);
  assert.equal(JSON.stringify(tracker.diagnostics).includes(secret), false);
});

test("recovers exact 401 and 403 statuses discarded by SDK AuthError", async () => {
  const secret = "private-provider-response";
  for (const status of [401, 403]) {
    const tracker = createPaddleOcrFetchTracker(async () =>
      new Response(JSON.stringify({ message: secret }), {
        status,
        headers: { "content-type": "application/json" },
      }),
    );
    const client = new PaddleOCRClient({
      token: "fixture-token",
      fetch: tracker.fetch,
    });

    await assert.rejects(client.getStatus("fixture-job"), (error) => {
      assert.equal(error.name, "AuthError");
      assert.equal(error.statusCode, undefined);
      return true;
    });

    const classified = classifyPaddleOcrFailure(
      { name: "AuthError" },
      tracker.diagnostics,
    );
    assert.equal(classified.category, "authentication_error");
    assert.equal(classified.httpStatus, status);
    assert.equal(JSON.stringify(classified).includes(secret), false);
  }
});

test("sanitizes network failures and never retains exception messages", async () => {
  const secret = "private-network-detail";
  const networkError = Object.assign(new Error(secret), {
    code: "ENOTFOUND",
  });
  const tracker = createPaddleOcrFetchTracker(async () => {
    throw networkError;
  });

  await assert.rejects(tracker.fetch("https://provider.invalid"));
  const classified = classifyPaddleOcrFailure(
    { name: "NetworkError", message: secret },
    tracker.diagnostics,
  );

  assert.deepEqual(tracker.diagnostics, {
    httpStatus: null,
    providerCode: null,
    networkCode: "ENOTFOUND",
  });
  assert.equal(classified.category, "network_error");
  assert.equal(JSON.stringify(classified).includes(secret), false);
});

test("rejects unsafe provider and network metadata", () => {
  assert.deepEqual(
    classifyPaddleOcrFailure(
      { name: "APIError", statusCode: 200 },
      {
        httpStatus: 200,
        providerCode: "token-secret",
        networkCode: "raw-error-message",
      },
    ),
    {
      category: "provider_error",
      httpStatus: 200,
      providerCode: null,
      networkCode: null,
    },
  );
});
