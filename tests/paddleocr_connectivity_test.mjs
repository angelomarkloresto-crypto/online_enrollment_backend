import assert from "node:assert/strict";
import test from "node:test";
import { diagnosePaddleOcrConnectivity } from "../ocr/paddleocr_connectivity_probe.mjs";

function successfulDependencies(overrides = {}) {
  return {
    lookup: async () => [{ address: "203.0.113.10", family: 4 }],
    connectTcp: async () => {},
    connectTls: async () => {},
    fetchImpl: async () => ({ status: 401 }),
    ...overrides,
  };
}

test("sends a bounded authenticated multipart preflight without a file", async () => {
  const fetchCalls = [];
  const phaseOrder = [];
  const accessToken = "fixture-access-token";
  const result = await diagnosePaddleOcrConnectivity({
    environment: { PADDLEOCR_ACCESS_TOKEN: accessToken },
    nodeVersion: "v24.13.0",
    lookup: async () => {
      phaseOrder.push("dns");
      return [{ address: "203.0.113.10", family: 4 }];
    },
    connectTcp: async (hostname, port) => {
      phaseOrder.push("tcp");
      assert.equal(hostname, "paddleocr.aistudio-app.com");
      assert.equal(port, 443);
    },
    connectTls: async (hostname, port) => {
      phaseOrder.push("tls");
      assert.equal(hostname, "paddleocr.aistudio-app.com");
      assert.equal(port, 443);
    },
    fetchImpl: async (url, options) => {
      phaseOrder.push("http");
      fetchCalls.push({ url: String(url), options });
      return {
        status: 200,
        headers: { get: () => "application/json" },
        clone: () => ({
          json: async () => ({ code: 10002, msg: "safe to omit" }),
        }),
        body: { cancel: async () => {} },
      };
    },
  });

  assert.equal(result.dns.status, "success");
  assert.equal(result.tcp.status, "success");
  assert.equal(result.tls.status, "success");
  assert.equal(result.http_status, 200);
  assert.equal(result.provider_code, 10002);
  assert.equal(result.fetch_error_code, null);
  assert.equal(result.request_check, "provider_rejected");
  assert.equal(fetchCalls.length, 1);
  assert.equal(fetchCalls[0].options.method, "POST");
  assert.equal(
    fetchCalls[0].options.headers.Authorization,
    `Bearer ${accessToken}`,
  );
  assert.equal(fetchCalls[0].options.body instanceof FormData, true);
  assert.deepEqual(
    [...fetchCalls[0].options.body.keys()].sort(),
    ["model", "optionalPayload"],
  );
  assert.equal(
    fetchCalls[0].options.body.get("model"),
    "PaddleOCR-VL-1.6",
  );
  assert.equal(fetchCalls[0].options.body.get("optionalPayload"), "{}");
  assert.match(fetchCalls[0].url, /\/api\/v2\/ocr\/jobs$/);
  assert.deepEqual(phaseOrder, ["dns", "tcp", "tls", "http"]);
  assert.equal(JSON.stringify(result).includes(accessToken), false);
  assert.equal(JSON.stringify(result).includes("safe to omit"), false);
});

test("reports a DNS failure using only an allowlisted code", async () => {
  const result = await diagnosePaddleOcrConnectivity({
    environment: {},
    ...successfulDependencies(),
    lookup: async () => {
      throw Object.assign(new Error("private resolver message"), {
        code: "ENOTFOUND",
      });
    },
  });

  assert.deepEqual(result.dns, {
    status: "failure",
    error_code: "ENOTFOUND",
  });
  assert.deepEqual(result.tcp, {
    status: "skipped",
    error_code: "DNS_FAILED",
  });
  assert.deepEqual(result.tls, {
    status: "skipped",
    error_code: "DNS_FAILED",
  });
  assert.equal(JSON.stringify(result).includes("private resolver message"), false);
});

test("reports TCP connection failures without exception text", async () => {
  const result = await diagnosePaddleOcrConnectivity({
    environment: {},
    ...successfulDependencies({
      connectTcp: async () => {
        throw Object.assign(new Error("raw socket details"), {
          code: "ECONNREFUSED",
        });
      },
    }),
  });

  assert.deepEqual(result.tcp, {
    status: "failure",
    error_code: "ECONNREFUSED",
  });
  assert.deepEqual(result.tls, {
    status: "skipped",
    error_code: "TCP_FAILED",
  });
  assert.equal(JSON.stringify(result).includes("raw socket details"), false);
});

test("reports TLS certificate failures without certificate details", async () => {
  const result = await diagnosePaddleOcrConnectivity({
    environment: {},
    ...successfulDependencies({
      connectTls: async () => {
        throw Object.assign(new Error("certificate detail"), {
          code: "CERT_HAS_EXPIRED",
        });
      },
    }),
  });

  assert.deepEqual(result.tls, {
    status: "failure",
    error_code: "CERT_HAS_EXPIRED",
  });
  assert.equal(JSON.stringify(result).includes("certificate detail"), false);
});

test("times out a stalled phase and does not increase its deadline", async () => {
  const result = await diagnosePaddleOcrConnectivity({
    environment: {},
    timeoutMs: 10,
    ...successfulDependencies({
      connectTcp: () => new Promise(() => {}),
    }),
  });

  assert.deepEqual(result.tcp, {
    status: "failure",
    error_code: "PROBE_TIMEOUT",
  });
});

test("aborts a stalled HTTP fetch when its phase times out", async () => {
  let fetchSignal;
  const result = await diagnosePaddleOcrConnectivity({
    environment: { PADDLEOCR_ACCESS_TOKEN: "fixture-token" },
    timeoutMs: 10,
    ...successfulDependencies({
      fetchImpl: (_url, { signal }) => {
        fetchSignal = signal;
        return new Promise((_resolve, reject) => {
          signal.addEventListener(
            "abort",
            () => reject(Object.assign(new Error(), { name: "AbortError" })),
            { once: true },
          );
        });
      },
    }),
  });

  assert.equal(fetchSignal.aborted, true);
  assert.equal(result.fetch_error_code, "PROBE_TIMEOUT");
});

test("cancels the HTTP response body when body disposal stalls past timeout", async () => {
  let bodyCancellationObserved = false;
  const result = await diagnosePaddleOcrConnectivity({
    environment: { PADDLEOCR_ACCESS_TOKEN: "fixture-token" },
    timeoutMs: 10,
    ...successfulDependencies({
      fetchImpl: async () => ({
        status: 200,
        body: {
          cancel: () => {
            bodyCancellationObserved = true;
            return new Promise(() => {});
          },
        },
      }),
    }),
  });

  assert.equal(bodyCancellationObserved, true);
  assert.equal(result.fetch_error_code, "PROBE_TIMEOUT");
  assert.equal(result.http_status, null);
});

test("reports HTTP status and proxy-variable presence without values or bodies", async () => {
  const proxyValue = "http://proxy-user:proxy-password@proxy.invalid";
  const secretValue = "not-a-paddle-token";
  let bodyCancellationObserved = false;
  const result = await diagnosePaddleOcrConnectivity({
    environment: {
      HTTPS_PROXY: proxyValue,
      PADDLEOCR_ACCESS_TOKEN: secretValue,
    },
    ...successfulDependencies({
      fetchImpl: async () => ({
        status: 503,
        headers: { get: () => "text/plain" },
        body: {
          cancel: async () => {
            bodyCancellationObserved = true;
          },
        },
        rawBody: `${proxyValue} ${secretValue}`,
      }),
    }),
  });

  assert.equal(result.proxy_variables_present, true);
  assert.equal(result.http_status, 503);
  assert.equal(result.provider_code, null);
  assert.equal(result.request_check, "other_http_response");
  assert.equal(bodyCancellationObserved, true);
  assert.equal(JSON.stringify(result).includes(proxyValue), false);
  assert.equal(JSON.stringify(result).includes(secretValue), false);
});

test("rejects unsafe or non-approved diagnostic destinations before probing", async (t) => {
  const invalidUrls = [
    ["localhost", "https://localhost"],
    ["IPv4 loopback", "https://127.0.0.1"],
    ["IPv6 loopback", "https://[::1]"],
    ["private IPv4 address", "https://10.0.0.1"],
    ["private IPv4 range", "https://192.168.1.25"],
    ["arbitrary public hostname", "https://example.com"],
    ["alternate port", "https://paddleocr.aistudio-app.com:8443"],
    ["URL credentials", "https://user:password@paddleocr.aistudio-app.com"],
    ["query string", "https://paddleocr.aistudio-app.com/?redirect=example.com"],
    ["fragment", "https://paddleocr.aistudio-app.com/#fragment"],
    ["non-HTTPS URL", "http://paddleocr.aistudio-app.com"],
    ["alternate path", "https://paddleocr.aistudio-app.com/other"],
  ];

  for (const [label, baseUrl] of invalidUrls) {
    await t.test(label, async () => {
      let probeCalled = false;
      const dependencies = {
        lookup: async () => {
          probeCalled = true;
          return [{ address: "203.0.113.10", family: 4 }];
        },
        connectTcp: async () => {
          probeCalled = true;
        },
        connectTls: async () => {
          probeCalled = true;
        },
        fetchImpl: async () => {
          probeCalled = true;
          return { status: 200 };
        },
      };
      const result = await diagnosePaddleOcrConnectivity({
        environment: { PADDLEOCR_BASE_URL: baseUrl },
        ...dependencies,
      });

      assert.equal(probeCalled, false);
      assert.equal(result.destination_hostname, null);
      assert.equal(result.fetch_error_code, "INVALID_BASE_URL");
      assert.deepEqual(result.dns, {
        status: "failure",
        error_code: "INVALID_BASE_URL",
      });
    });
  }
});

test("allows only the approved PaddleOCR hostname and uses its fixed probe route", async () => {
  let fetchedUrl;
  const result = await diagnosePaddleOcrConnectivity({
    environment: {
      PADDLEOCR_BASE_URL: "https://PADDLEOCR.AISTUDIO-APP.COM:443/",
      PADDLEOCR_ACCESS_TOKEN: "fixture-token",
    },
    ...successfulDependencies({
      fetchImpl: async (url) => {
        fetchedUrl = String(url);
        return { status: 401 };
      },
    }),
  });

  assert.equal(result.destination_hostname, "paddleocr.aistudio-app.com");
  assert.equal(
    fetchedUrl,
    "https://paddleocr.aistudio-app.com/api/v2/ocr/jobs",
  );
});

test("does not submit without a provider token", async () => {
  let fetchCalled = false;
  const result = await diagnosePaddleOcrConnectivity({
    environment: {},
    ...successfulDependencies({
      fetchImpl: async () => {
        fetchCalled = true;
        return { status: 400 };
      },
    }),
  });

  assert.equal(fetchCalled, false);
  assert.equal(result.http_status, null);
  assert.equal(result.fetch_error_code, "TOKEN_MISSING");
  assert.equal(result.request_check, "token_missing");
});

test("reports a socket failure from the authenticated POST without retrying", async () => {
  let attempts = 0;
  const result = await diagnosePaddleOcrConnectivity({
    environment: { PADDLEOCR_ACCESS_TOKEN: "fixture-token" },
    ...successfulDependencies({
      fetchImpl: async () => {
        attempts += 1;
        throw Object.assign(new Error("other side closed"), {
          cause: Object.assign(new Error("other side closed"), {
            code: "UND_ERR_SOCKET",
          }),
        });
      },
    }),
  });

  assert.equal(attempts, 1);
  assert.equal(result.http_status, null);
  assert.equal(result.fetch_error_code, "UND_ERR_SOCKET");
  assert.equal(result.request_check, "network_error");
});

test("reports invalid configured host without exposing it", async () => {
  const result = await diagnosePaddleOcrConnectivity({
    environment: {
      PADDLEOCR_BASE_URL: "https://user:password@internal.invalid",
    },
    ...successfulDependencies(),
  });

  assert.equal(result.destination_hostname, null);
  assert.equal(result.fetch_error_code, "INVALID_BASE_URL");
  assert.equal(JSON.stringify(result).includes("password"), false);
  assert.equal(JSON.stringify(result).includes("internal.invalid"), false);
});
