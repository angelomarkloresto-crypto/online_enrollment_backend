import assert from "node:assert/strict";
import { createRequire } from "node:module";
import { mkdtempSync, rmSync, writeFileSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import test from "node:test";
import {
  classifyPaddleOcrFailure,
  createPaddleOcrFetchTracker,
} from "../ocr/paddleocr_diagnostics.mjs";

const require = createRequire(new URL("../ocr/package.json", import.meta.url));
const { PaddleOCRClient } = require("@paddleocr/api-sdk");

function summarizeFormData(formData) {
  return Array.from(formData.entries(), ([name, value]) => [
    name,
    typeof value === "string"
      ? value
      : { name: value.name, size: value.size, type: value.type },
  ]);
}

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
        timeoutKind: null,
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
    const providerError = classifyPaddleOcrFailure(
      {},
      { httpStatus: status },
    );
    assert.equal(providerError.category, "provider_error");
    assert.equal(providerError.timeoutKind, null);
  }
});

test("classifies SDK and network timeouts separately from network failures", () => {
  const requestTimeout = classifyPaddleOcrFailure({
    name: "RequestTimeoutError",
  });
  assert.equal(requestTimeout.category, "upstream_timeout");
  assert.equal(requestTimeout.timeoutKind, "request_timeout");

  const pollTimeout = classifyPaddleOcrFailure({ name: "PollTimeoutError" });
  assert.equal(pollTimeout.category, "upstream_timeout");
  assert.equal(pollTimeout.timeoutKind, "poll_timeout");

  const callerAbort = classifyPaddleOcrFailure({ name: "AbortError" });
  assert.equal(callerAbort.timeoutKind, null);

  const connectionTimeout = classifyPaddleOcrFailure(
    { name: "NetworkError" },
    { networkCode: "UND_ERR_CONNECT_TIMEOUT" },
  );
  assert.equal(connectionTimeout.category, "upstream_timeout");
  assert.equal(connectionTimeout.timeoutKind, "connection_timeout");

  const networkTimeout = classifyPaddleOcrFailure(
    { name: "NetworkError" },
    { networkCode: "ETIMEDOUT" },
  );
  assert.equal(networkTimeout.category, "upstream_timeout");
  assert.equal(networkTimeout.timeoutKind, "network_timeout");

  const headerTimeout = classifyPaddleOcrFailure(
    { name: "NetworkError" },
    { networkCode: "UND_ERR_HEADERS_TIMEOUT" },
  );
  assert.equal(headerTimeout.category, "upstream_timeout");
  assert.equal(headerTimeout.timeoutKind, "request_timeout");

  assert.equal(
    classifyPaddleOcrFailure(
      { name: "NetworkError" },
      { networkCode: "ENOTFOUND" },
    ).category,
    "network_error",
  );
  assert.equal(
    classifyPaddleOcrFailure(
      { name: "NetworkError" },
      { networkCode: "UND_ERR_SOCKET" },
    ).category,
    "network_error",
  );
});

test("retries idempotent GETs after connection timeouts and socket resets", async () => {
  for (const networkCode of ["UND_ERR_CONNECT_TIMEOUT", "UND_ERR_SOCKET"]) {
    let attempts = 0;
    const delays = [];
    const tracker = createPaddleOcrFetchTracker(
      async () => {
        attempts += 1;
        if (attempts === 1) {
          throw Object.assign(new Error("private socket detail"), {
            code: networkCode,
          });
        }
        return new Response("ok", { status: 200 });
      },
      { sleep: async (milliseconds) => delays.push(milliseconds) },
    );

    const response = await tracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs/job-123",
      { method: "GET" },
    );

    assert.equal(response.status, 200);
    assert.equal(attempts, 2);
    assert.deepEqual(delays, [200]);
    assert.deepEqual(tracker.diagnostics, {
      httpStatus: null,
      providerCode: null,
      networkCode: null,
      requestPhase: "job_poll",
      retryCount: 1,
      errorName: null,
      errorCode: null,
      errorMessage: null,
      causeName: null,
      causeCode: null,
      causeMessage: null,
    });
    assert.equal(
      JSON.stringify(tracker.diagnostics).includes("private socket detail"),
      false,
    );
  }
});

test("exhausts bounded retries for a failing GET", async () => {
  let attempts = 0;
  const delays = [];
  const tracker = createPaddleOcrFetchTracker(
    async () => {
      attempts += 1;
      throw Object.assign(new Error("private connect detail"), {
        code: "UND_ERR_CONNECT_TIMEOUT",
      });
    },
    { sleep: async (milliseconds) => delays.push(milliseconds) },
  );

  await assert.rejects(
    tracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs/job-123",
      { method: "GET" },
    ),
  );

  assert.equal(attempts, 3);
  assert.deepEqual(delays, [200, 600]);
  assert.deepEqual(tracker.diagnostics, {
    httpStatus: null,
    providerCode: null,
    networkCode: "UND_ERR_CONNECT_TIMEOUT",
    requestPhase: "job_poll",
    retryCount: 2,
    errorName: "Error",
    errorCode: "UND_ERR_CONNECT_TIMEOUT",
    errorMessage: "unrecognized network failure",
    causeName: null,
    causeCode: null,
    causeMessage: null,
  });
  assert.equal(
    JSON.stringify(tracker.diagnostics).includes("private connect detail"),
    false,
  );
});

test("aborts during backoff without issuing another request", async () => {
  const controller = new AbortController();
  let attempts = 0;
  let backoffStarted = false;
  const tracker = createPaddleOcrFetchTracker(
    async () => {
      attempts += 1;
      throw Object.assign(new Error("connect timeout"), {
        code: "UND_ERR_CONNECT_TIMEOUT",
      });
    },
    {
      sleep: (_milliseconds, signal) =>
        new Promise((_resolve, reject) => {
          signal.addEventListener(
            "abort",
            () => reject(signal.reason),
            { once: true },
          );
          backoffStarted = true;
          controller.abort();
        }),
    },
  );

  await assert.rejects(
    tracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs/job-123",
      { method: "GET", signal: controller.signal },
    ),
    { name: "AbortError" },
  );

  assert.equal(backoffStarted, true);
  assert.equal(attempts, 1);
  assert.equal(tracker.diagnostics.retryCount, 0);
});

test("recovers SDK document parsing after a pre-connect POST timeout", async () => {
  const directory = mkdtempSync(path.join(tmpdir(), "paddleocr-retry-"));
  const imagePath = path.join(directory, "fixture.jpg");
  writeFileSync(imagePath, Buffer.from("synthetic image"));

  let submitAttempts = 0;
  let acceptedJobs = 0;
  const formDataBodies = [];
  let expectedBody;
  const tracker = createPaddleOcrFetchTracker(async (input, init) => {
    const url = String(input);
    if (init.method === "POST") {
      submitAttempts += 1;
      assert.equal(init.body instanceof FormData, true);
      formDataBodies.push(init.body);
      if (submitAttempts === 1) {
        expectedBody = summarizeFormData(init.body);
        init.body.delete("model");
        throw Object.assign(new Error("connect timeout"), {
          code: "UND_ERR_CONNECT_TIMEOUT",
        });
      }
      assert.deepEqual(summarizeFormData(init.body), expectedBody);
      acceptedJobs += 1;
      return new Response(
        JSON.stringify({ code: 0, data: { jobId: "job-1" } }),
        { status: 200, headers: { "content-type": "application/json" } },
      );
    }
    if (url.endsWith("/api/v2/ocr/jobs/job-1")) {
      return new Response(
        JSON.stringify({
          code: 0,
          data: {
            state: "done",
            resultUrl: { jsonUrl: "https://results.invalid/job-1.jsonl" },
          },
        }),
        { status: 200, headers: { "content-type": "application/json" } },
      );
    }
    return new Response(
      `${JSON.stringify({
        result: {
          layoutParsingResults: [{ markdown: { text: "recognized text" } }],
        },
      })}\n`,
      { status: 200 },
    );
  }, { sleep: async () => {} });
  const client = new PaddleOCRClient({
    token: "fixture-token",
    requestTimeout: 1000,
    pollTimeout: 5000,
    fetch: tracker.fetch,
  });

  try {
    const result = await client.parseDocument({
      filePath: imagePath,
      model: "PaddleOCR-VL-1.6",
    });

    assert.equal(result.pages[0].markdownText, "recognized text");
    assert.equal(submitAttempts, 2);
    assert.equal(acceptedJobs, 1);
    assert.notEqual(formDataBodies[0], formDataBodies[1]);
    assert.equal(
      formDataBodies[1].get("model"),
      "PaddleOCR-VL-1.6",
    );
    assert.equal(tracker.diagnostics.retryCount, 1);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
});

test("does not retry an ambiguous POST socket reset or provider HTTP error", async () => {
  let submissionAttempts = 0;
  let acceptedJobs = 0;
  const socketTracker = createPaddleOcrFetchTracker(async () => {
    submissionAttempts += 1;
    acceptedJobs += 1;
    throw Object.assign(new Error("socket closed after send"), {
      code: "UND_ERR_SOCKET",
    });
  }, { sleep: async () => assert.fail("Ambiguous POST failures must not retry.") });

  await assert.rejects(
    socketTracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs",
      { method: "POST", body: new FormData() },
    ),
  );
  assert.equal(submissionAttempts, 1);
  assert.equal(acceptedJobs, 1);
  assert.equal(socketTracker.diagnostics.retryCount, 0);

  let providerAttempts = 0;
  const providerTracker = createPaddleOcrFetchTracker(async () => {
    providerAttempts += 1;
    return new Response(JSON.stringify({ code: 42, msg: "rejected" }), {
      status: 401,
      headers: { "content-type": "application/json" },
    });
  }, { sleep: async () => assert.fail("Provider errors must not retry.") });

  const response = await providerTracker.fetch(
    "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs",
    { method: "POST", body: new FormData() },
  );
  assert.equal(response.status, 401);
  assert.equal(providerAttempts, 1);
  assert.equal(providerTracker.diagnostics.retryCount, 0);
});

test("captures safe nested socket failure details without retrying job submission", async () => {
  const secret = "document-or-token-secret";
  const socketError = Object.assign(new Error(`other side closed ${secret}`), {
    name: "SocketError",
    code: "UND_ERR_SOCKET",
  });
  const fetchError = new TypeError("fetch failed", { cause: socketError });
  let attempts = 0;
  const tracker = createPaddleOcrFetchTracker(async () => {
    attempts += 1;
    throw fetchError;
  }, { sleep: async () => assert.fail("An ambiguous socket failure must not retry.") });

  await assert.rejects(
    tracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs",
      { method: "POST", body: new FormData() },
    ),
  );

  assert.equal(attempts, 1);
  assert.deepEqual(tracker.diagnostics, {
    httpStatus: null,
    providerCode: null,
    networkCode: "UND_ERR_SOCKET",
    requestPhase: "job_submission",
    retryCount: 0,
    errorName: "TypeError",
    errorCode: null,
    errorMessage: "fetch failed",
    causeName: "SocketError",
    causeCode: "UND_ERR_SOCKET",
    causeMessage: "unrecognized network failure",
  });
  assert.equal(JSON.stringify(tracker.diagnostics).includes(secret), false);
});

test("records a connect-timeout retry followed by an ambiguous socket failure", async () => {
  const socketError = Object.assign(new Error("other side closed"), {
    name: "SocketError",
    code: "UND_ERR_SOCKET",
  });
  let attempts = 0;
  const tracker = createPaddleOcrFetchTracker(async () => {
    attempts += 1;
    if (attempts === 1) {
      throw Object.assign(new Error("Connect Timeout Error"), {
        code: "UND_ERR_CONNECT_TIMEOUT",
      });
    }
    throw new TypeError("fetch failed", { cause: socketError });
  }, { sleep: async () => {} });

  await assert.rejects(
    tracker.fetch(
      "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs",
      { method: "POST", body: new FormData() },
    ),
  );

  assert.equal(attempts, 2);
  assert.equal(tracker.diagnostics.retryCount, 1);
  assert.equal(tracker.diagnostics.networkCode, "UND_ERR_SOCKET");
  assert.equal(tracker.diagnostics.requestPhase, "job_submission");
  assert.equal(tracker.diagnostics.errorMessage, "fetch failed");
  assert.equal(tracker.diagnostics.causeCode, "UND_ERR_SOCKET");
  assert.equal(tracker.diagnostics.causeMessage, "other side closed");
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
    requestPhase: "result_download",
    retryCount: 0,
    errorName: null,
    errorCode: null,
    errorMessage: null,
    causeName: null,
    causeCode: null,
    causeMessage: null,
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
    requestPhase: "result_download",
    retryCount: 0,
    errorName: "Error",
    errorCode: "ENOTFOUND",
    errorMessage: "unrecognized network failure",
    causeName: null,
    causeCode: null,
    causeMessage: null,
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
      timeoutKind: null,
    },
  );
});
