import { lookup as dnsLookup } from "node:dns/promises";
import { createConnection as createTcpConnection } from "node:net";
import { connect as createTlsConnection } from "node:tls";
import { resolve } from "node:path";
import { pathToFileURL } from "node:url";

const DEFAULT_BASE_URL = "https://paddleocr.aistudio-app.com";
const ALLOWED_HOSTNAME = "paddleocr.aistudio-app.com";
const PROBE_ENDPOINT = `${DEFAULT_BASE_URL}/api/v2/ocr/jobs`;
const DEFAULT_TIMEOUT_MS = 3000;
const SAFE_ERROR_CODES = new Set([
  "CERT_HAS_EXPIRED",
  "DEPTH_ZERO_SELF_SIGNED_CERT",
  "EAI_AGAIN",
  "ECONNABORTED",
  "ECONNREFUSED",
  "ECONNRESET",
  "DNS_FAILED",
  "ENODATA",
  "ENETUNREACH",
  "ENOTFOUND",
  "EHOSTUNREACH",
  "ETIMEDOUT",
  "ERR_NETWORK",
  "ERR_TLS_CERT_ALTNAME_INVALID",
  "INVALID_BASE_URL",
  "OTHER",
  "PROBE_TIMEOUT",
  "TCP_FAILED",
  "UND_ERR_ABORTED",
  "UND_ERR_BODY_TIMEOUT",
  "UND_ERR_CONNECT_TIMEOUT",
  "UND_ERR_HEADERS_TIMEOUT",
  "UND_ERR_SOCKET",
  "UNABLE_TO_VERIFY_LEAF_SIGNATURE",
]);
const PROXY_VARIABLES = [
  "ALL_PROXY",
  "HTTP_PROXY",
  "HTTPS_PROXY",
  "NO_PROXY",
  "all_proxy",
  "http_proxy",
  "https_proxy",
  "no_proxy",
];

function safeErrorCode(error) {
  if (error?.name === "AbortError" || error?.name === "TimeoutError") {
    return "PROBE_TIMEOUT";
  }

  const seen = new Set();
  let current = error;
  for (let depth = 0; depth < 4 && current && !seen.has(current); depth += 1) {
    seen.add(current);
    if (SAFE_ERROR_CODES.has(current.code)) {
      return current.code;
    }
    current = current.cause;
  }

  return "OTHER";
}

function failedPhase(errorCode) {
  return {
    status: "failure",
    error_code: SAFE_ERROR_CODES.has(errorCode) ? errorCode : "OTHER",
  };
}

function skippedPhase(errorCode) {
  return {
    phase: { status: "skipped", error_code: errorCode },
    value: null,
  };
}

async function runPhase(action, timeoutMs) {
  const controller = new AbortController();
  let timer;
  const timeout = new Promise((resolve, reject) => {
    timer = setTimeout(() => {
      controller.abort();
      const error = new Error();
      error.code = "PROBE_TIMEOUT";
      reject(error);
    }, timeoutMs);
  });

  try {
    const value = await Promise.race([
      Promise.resolve().then(() => action(controller.signal)),
      timeout,
    ]);
    return {
      phase: { status: "success", error_code: null },
      value,
    };
  } catch (error) {
    return {
      phase: failedPhase(safeErrorCode(error)),
      value: null,
    };
  } finally {
    clearTimeout(timer);
  }
}

function waitForSocket(socket, eventName, signal) {
  return new Promise((resolve, reject) => {
    const cleanup = () => {
      signal.removeEventListener("abort", onAbort);
      socket.removeListener(eventName, onConnect);
      socket.removeListener("error", onError);
    };
    const onConnect = () => {
      cleanup();
      resolve();
    };
    const onError = (error) => {
      cleanup();
      reject(error);
    };
    const onAbort = () => {
      cleanup();
      const error = new Error();
      error.code = "PROBE_TIMEOUT";
      socket.destroy();
      reject(error);
    };

    socket.once(eventName, onConnect);
    socket.once("error", onError);
    signal.addEventListener("abort", onAbort, { once: true });
    if (signal.aborted) {
      onAbort();
    }
  });
}

async function tcpConnect(hostname, port, signal) {
  const socket = createTcpConnection({ host: hostname, port });
  try {
    await waitForSocket(socket, "connect", signal);
  } finally {
    socket.destroy();
  }
}

async function tlsConnect(hostname, port, signal) {
  const socket = createTlsConnection({
    host: hostname,
    port,
    rejectUnauthorized: true,
    servername: hostname,
  });
  try {
    await waitForSocket(socket, "secureConnect", signal);
  } finally {
    socket.destroy();
  }
}

function resolveTarget(baseUrl) {
  try {
    const base = new URL(baseUrl);
    if (
      base.protocol !== "https:" ||
      base.hostname !== ALLOWED_HOSTNAME ||
      base.username !== "" ||
      base.password !== "" ||
      base.search !== "" ||
      base.hash !== "" ||
      base.port !== "" ||
      base.pathname !== "/"
    ) {
      return null;
    }

    return {
      hostname: ALLOWED_HOSTNAME,
      endpoint: PROBE_ENDPOINT,
    };
  } catch {
    return null;
  }
}

function proxyVariablesPresent(environment) {
  return PROXY_VARIABLES.some(
    (name) =>
      typeof environment[name] === "string" &&
      environment[name].trim() !== "",
  );
}

function invalidTargetResult(nodeVersion, hasProxyVariables) {
  return {
    node_version: nodeVersion,
    destination_hostname: null,
    proxy_variables_present: hasProxyVariables,
    dns: failedPhase("INVALID_BASE_URL"),
    tcp: failedPhase("INVALID_BASE_URL"),
    tls: failedPhase("INVALID_BASE_URL"),
    http_status: null,
    fetch_error_code: "INVALID_BASE_URL",
  };
}

export async function diagnosePaddleOcrConnectivity({
  environment = process.env,
  nodeVersion = process.version,
  timeoutMs = DEFAULT_TIMEOUT_MS,
  lookup = (hostname) => dnsLookup(hostname, { all: true }),
  connectTcp: connectTcpImpl = tcpConnect,
  connectTls: connectTlsImpl = tlsConnect,
  fetchImpl = globalThis.fetch,
} = {}) {
  const hasProxyVariables = proxyVariablesPresent(environment);
  const configuredBase =
    typeof environment.PADDLEOCR_BASE_URL === "string" &&
    environment.PADDLEOCR_BASE_URL.trim() !== ""
      ? environment.PADDLEOCR_BASE_URL.trim()
      : DEFAULT_BASE_URL;
  const target = resolveTarget(configuredBase);

  if (!target) {
    return invalidTargetResult(nodeVersion, hasProxyVariables);
  }

  const dnsResult = await runPhase(async () => {
    const addresses = await lookup(target.hostname);
    if (!Array.isArray(addresses) || addresses.length === 0) {
      const error = new Error();
      error.code = "ENODATA";
      throw error;
    }
  }, timeoutMs);
  const tcpResult = dnsResult.phase.status === "success"
    ? await runPhase(
      (signal) => connectTcpImpl(target.hostname, 443, signal),
      timeoutMs,
    )
    : skippedPhase("DNS_FAILED");
  const tlsResult = tcpResult.phase.status === "success"
    ? await runPhase(
      (signal) => connectTlsImpl(target.hostname, 443, signal),
      timeoutMs,
    )
    : skippedPhase(
      tcpResult.phase.status === "failure" ? "TCP_FAILED" : "DNS_FAILED",
    );

  let httpStatus = null;
  const fetchResult = await runPhase(async (signal) => {
    if (typeof fetchImpl !== "function") {
      const error = new Error();
      error.code = "OTHER";
      throw error;
    }
    let response = null;
    let bodyCancellationStarted = false;
    const cancelResponseBody = () => {
      if (
        bodyCancellationStarted ||
        typeof response?.body?.cancel !== "function"
      ) {
        return Promise.resolve();
      }

      bodyCancellationStarted = true;
      try {
        return Promise.resolve(response.body.cancel()).catch(() => {});
      } catch {
        return Promise.resolve();
      }
    };
    const cancelBodyOnAbort = () => {
      void cancelResponseBody();
    };
    signal.addEventListener("abort", cancelBodyOnAbort, { once: true });
    try {
      response = await fetchImpl(target.endpoint, {
        method: "GET",
        signal,
      });
      if (!Number.isInteger(response?.status)
          || response.status < 100
          || response.status > 599) {
        const error = new Error();
        error.code = "OTHER";
        throw error;
      }

      httpStatus = response.status;
    } finally {
      signal.removeEventListener("abort", cancelBodyOnAbort);
      await cancelResponseBody();
    }
  }, timeoutMs);

  return {
    node_version: nodeVersion,
    destination_hostname: target.hostname,
    proxy_variables_present: hasProxyVariables,
    dns: dnsResult.phase,
    tcp: tcpResult.phase,
    tls: tlsResult.phase,
    http_status: fetchResult.phase.status === "success" ? httpStatus : null,
    fetch_error_code:
      fetchResult.phase.status === "failure"
        ? fetchResult.phase.error_code
        : null,
  };
}

function fallbackResult() {
  return {
    node_version: process.version,
    destination_hostname: null,
    proxy_variables_present: proxyVariablesPresent(process.env),
    dns: failedPhase("OTHER"),
    tcp: failedPhase("OTHER"),
    tls: failedPhase("OTHER"),
    http_status: null,
    fetch_error_code: "OTHER",
  };
}

const invokedPath = process.argv[1]
  ? pathToFileURL(resolve(process.argv[1])).href
  : null;
if (invokedPath === import.meta.url) {
  diagnosePaddleOcrConnectivity()
    .catch(() => fallbackResult())
    .then((result) => {
      process.stdout.write(`${JSON.stringify(result)}\n`);
    });
}
