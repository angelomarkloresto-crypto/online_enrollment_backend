const NETWORK_ERROR_CODES = new Set([
  "CERT_HAS_EXPIRED",
  "ECONNABORTED",
  "ECONNREFUSED",
  "ECONNRESET",
  "EAI_AGAIN",
  "EHOSTUNREACH",
  "ENETUNREACH",
  "ENOTFOUND",
  "EPIPE",
  "ETIMEDOUT",
  "ERR_NETWORK",
  "ERR_TLS_CERT_ALTNAME_INVALID",
  "UND_ERR_ABORTED",
  "UND_ERR_BODY_TIMEOUT",
  "UND_ERR_CONNECT_TIMEOUT",
  "UND_ERR_HEADERS_TIMEOUT",
  "UND_ERR_SOCKET",
  "UNABLE_TO_VERIFY_LEAF_SIGNATURE",
]);

const TIMEOUT_ERROR_CODES = new Set([
  "ECONNABORTED",
  "ETIMEDOUT",
  "UND_ERR_BODY_TIMEOUT",
  "UND_ERR_CONNECT_TIMEOUT",
  "UND_ERR_HEADERS_TIMEOUT",
]);

const RETRYABLE_GET_ERROR_CODES = new Set([
  "ECONNABORTED",
  "ECONNRESET",
  "ETIMEDOUT",
  "UND_ERR_CONNECT_TIMEOUT",
  "UND_ERR_HEADERS_TIMEOUT",
  "UND_ERR_SOCKET",
]);
const RETRY_DELAYS_MS = [200, 600];
const REQUEST_PHASES = new Set([
  "job_submission",
  "job_poll",
  "result_download",
  "other_request",
]);

function requestMethod(input, init) {
  const method = init?.method ?? input?.method ?? "GET";
  return typeof method === "string" ? method.toUpperCase() : "OTHER";
}

function requestPhase(input, method) {
  let url;
  try {
    if (input instanceof URL) {
      url = input;
    } else if (typeof input === "string") {
      url = new URL(input);
    } else if (typeof input?.url === "string") {
      url = new URL(input.url);
    }
  } catch {
    return "other_request";
  }

  if (!url) {
    return "other_request";
  }
  if (method === "POST" && url.pathname.endsWith("/api/v2/ocr/jobs")) {
    return "job_submission";
  }
  if (method === "GET" && url.pathname.includes("/api/v2/ocr/jobs/")) {
    return "job_poll";
  }
  return "result_download";
}

function waitBeforeRetry(milliseconds, signal) {
  if (!signal) {
    return new Promise((resolve) => setTimeout(resolve, milliseconds));
  }
  if (signal.aborted) {
    return Promise.reject(
      signal.reason ?? new DOMException("The request was aborted.", "AbortError"),
    );
  }

  return new Promise((resolve, reject) => {
    const cleanup = () => signal.removeEventListener("abort", onAbort);
    const timer = setTimeout(() => {
      cleanup();
      resolve();
    }, milliseconds);
    const onAbort = () => {
      clearTimeout(timer);
      cleanup();
      reject(
        signal.reason ?? new DOMException("The request was aborted.", "AbortError"),
      );
    };
    signal.addEventListener("abort", onAbort, { once: true });
  });
}

function canRetry(method, networkCode) {
  if (method === "GET") {
    return RETRYABLE_GET_ERROR_CODES.has(networkCode);
  }

  // A connect timeout happens before an HTTP connection is established.
  // Other POST failures may occur after the provider accepted the OCR job.
  return method === "POST" && networkCode === "UND_ERR_CONNECT_TIMEOUT";
}

function copyFormData(formData) {
  const copy = new FormData();
  for (const [name, value] of formData.entries()) {
    if (typeof value === "string") {
      copy.append(name, value);
    } else {
      copy.append(name, value, value.name);
    }
  }
  return copy;
}

function createReplayableBodyFactory(body) {
  if (body === undefined || body === null || typeof body === "string") {
    return () => body;
  }
  if (typeof FormData !== "undefined" && body instanceof FormData) {
    const snapshot = copyFormData(body);
    return () => copyFormData(snapshot);
  }
  return null;
}

function safeHttpStatus(value) {
  return Number.isInteger(value) && value >= 100 && value <= 599
    ? value
    : null;
}

function safeProviderCode(value) {
  const parsed =
    typeof value === "number"
      ? value
      : typeof value === "string" && /^\d{1,9}$/.test(value)
        ? Number(value)
        : null;

  return Number.isSafeInteger(parsed) && parsed > 0 && parsed <= 999999999
    ? parsed
    : null;
}

function findProviderCode(payload) {
  if (!payload || typeof payload !== "object" || Array.isArray(payload)) {
    return null;
  }

  for (const key of ["code", "error_code", "errorCode"]) {
    const code = safeProviderCode(payload[key]);
    if (code !== null) {
      return code;
    }
  }

  return null;
}

function findNetworkCode(error) {
  const seen = new Set();
  let current = error;

  for (let depth = 0; depth < 4 && current && !seen.has(current); depth += 1) {
    seen.add(current);
    if (
      typeof current.code === "string" &&
      NETWORK_ERROR_CODES.has(current.code)
    ) {
      return current.code;
    }
    current = current.cause;
  }

  return null;
}

function safeErrorName(error) {
  return typeof error?.name === "string" &&
    /^[A-Za-z][A-Za-z0-9_.-]{0,63}$/.test(error.name)
    ? error.name
    : null;
}

function safeErrorCode(error) {
  return typeof error?.code === "string" &&
    NETWORK_ERROR_CODES.has(error.code)
    ? error.code
    : null;
}

function safeErrorMessage(error) {
  if (typeof error?.message !== "string") {
    return null;
  }

  const message = error.message.trim();
  const lowerMessage = message.toLowerCase();
  if (lowerMessage === "fetch failed") return "fetch failed";
  if (lowerMessage === "other side closed") return "other side closed";
  if (lowerMessage === "socket hang up") return "socket hang up";
  if (lowerMessage === "connect timeout error") return "connect timeout error";
  if (lowerMessage === "headers timeout error") return "headers timeout error";
  if (lowerMessage === "body timeout error") return "body timeout error";
  if (lowerMessage === "certificate has expired") return "certificate has expired";
  if (lowerMessage === "self-signed certificate") return "self-signed certificate";
  if (lowerMessage === "unable to verify the first certificate") {
    return "unable to verify the first certificate";
  }
  if (
    lowerMessage ===
    "client network socket disconnected before secure tls connection was established"
  ) {
    return "TLS connection ended before establishment";
  }

  const operationError = message.match(
    /^(connect|read|write) (ECONNRESET|ECONNREFUSED|ETIMEDOUT|EPIPE)$/i,
  );
  if (operationError) {
    return `${operationError[1].toLowerCase()} ${operationError[2].toUpperCase()}`;
  }

  const dnsError = message.match(
    /^getaddrinfo (EAI_AGAIN|ENODATA|ENOTFOUND)(?:\s+.*)?$/i,
  );
  if (dnsError) {
    return `getaddrinfo ${dnsError[1].toUpperCase()}`;
  }

  return "unrecognized network failure";
}

function safeNetworkErrorDetails(error) {
  const cause = error?.cause;
  return {
    errorName: safeErrorName(error),
    errorCode: safeErrorCode(error),
    errorMessage: safeErrorMessage(error),
    causeName: safeErrorName(cause),
    causeCode: safeErrorCode(cause),
    causeMessage: safeErrorMessage(cause),
  };
}

export function createPaddleOcrFetchTracker(
  fetchImplementation = fetch,
  { sleep = waitBeforeRetry } = {},
) {
  const diagnostics = {
    httpStatus: null,
    providerCode: null,
    networkCode: null,
    requestPhase: null,
    retryCount: 0,
    errorName: null,
    errorCode: null,
    errorMessage: null,
    causeName: null,
    causeCode: null,
    causeMessage: null,
  };

  const trackedFetch = async (input, init) => {
    const method = requestMethod(input, init);
    const phase = requestPhase(input, method);
    const signal = init?.signal ?? input?.signal;
    const isRequestInput =
      typeof Request !== "undefined" && input instanceof Request;
    const bodyFactory = isRequestInput
      ? null
      : createReplayableBodyFactory(init?.body);
    diagnostics.requestPhase = REQUEST_PHASES.has(phase)
      ? phase
      : "other_request";

    for (let attempt = 0; ; attempt += 1) {
      try {
        const requestInit =
          init === undefined || bodyFactory === null
            ? init
            : { ...init, body: bodyFactory() };
        const response = await fetchImplementation(input, requestInit);
        diagnostics.networkCode = null;
        Object.assign(diagnostics, {
          errorName: null,
          errorCode: null,
          errorMessage: null,
          causeName: null,
          causeCode: null,
          causeMessage: null,
        });
        const status = safeHttpStatus(response?.status);
        if (status !== null && response.ok === false) {
          diagnostics.httpStatus = status;
        }

        const contentType = response?.headers?.get("content-type") ?? "";
        if (
          typeof contentType === "string" &&
          /^(application\/json|application\/[^;]+\+json)(?:\s*;|$)/i.test(contentType)
        ) {
          try {
            const payload = await response.clone().json();
            const providerCode = findProviderCode(payload);
            if (providerCode !== null) {
              diagnostics.httpStatus = status ?? diagnostics.httpStatus;
              diagnostics.providerCode = providerCode;
            }
          } catch {
            // The SDK handles malformed response bodies; retain no body data here.
          }
        }

        return response;
      } catch (error) {
        const networkCode = findNetworkCode(error);
        diagnostics.networkCode = networkCode;
        Object.assign(diagnostics, safeNetworkErrorDetails(error));
        if (
          attempt >= RETRY_DELAYS_MS.length ||
          !canRetry(method, networkCode) ||
          bodyFactory === null ||
          signal?.aborted
        ) {
          throw error;
        }

        await sleep(RETRY_DELAYS_MS[attempt], signal);
        diagnostics.retryCount += 1;
      }
    }
  };

  return { fetch: trackedFetch, diagnostics };
}

export function classifyPaddleOcrFailure(error, metadata = {}) {
  const name = typeof error?.name === "string" ? error.name : "";
  const status =
    safeHttpStatus(metadata.httpStatus) ??
    safeHttpStatus(error?.statusCode);
  const providerCode = safeProviderCode(metadata.providerCode);
  const networkCode =
    typeof metadata.networkCode === "string" &&
    NETWORK_ERROR_CODES.has(metadata.networkCode)
      ? metadata.networkCode
      : findNetworkCode(error);
  let timeoutKind = null;
  if (name === "PollTimeoutError") {
    timeoutKind = "poll_timeout";
  } else if (networkCode === "UND_ERR_CONNECT_TIMEOUT") {
    timeoutKind = "connection_timeout";
  } else if (
    name === "RequestTimeoutError" ||
    networkCode === "UND_ERR_BODY_TIMEOUT" ||
    networkCode === "UND_ERR_HEADERS_TIMEOUT"
  ) {
    timeoutKind = "request_timeout";
  } else if (networkCode !== null && TIMEOUT_ERROR_CODES.has(networkCode)) {
    timeoutKind = "network_timeout";
  }

  let category = "provider_error";
  if (
    name === "RequestTimeoutError" ||
    name === "PollTimeoutError" ||
    name === "AbortError" ||
    (networkCode !== null && TIMEOUT_ERROR_CODES.has(networkCode))
  ) {
    category = "upstream_timeout";
  } else if (status === 401 || status === 403 || name === "AuthError") {
    category = "authentication_error";
  } else if (
    status === 400 ||
    status === 422 ||
    name === "InvalidRequestError"
  ) {
    category = "invalid_request";
  } else if (status === 429 || name === "RateLimitError") {
    category = "rate_limited";
  } else if (status !== null && status >= 500) {
    category = "provider_error";
  } else if (networkCode !== null || name === "NetworkError") {
    category = "network_error";
  } else if (
    name === "ResponseFormatError" ||
    name === "ResultParseError"
  ) {
    category = "invalid_provider_response";
  } else if (name === "JobFailedError") {
    category = "job_failed";
  } else if (providerCode !== null || name === "APIError") {
    category = "provider_error";
  }

  return {
    category,
    httpStatus: status,
    providerCode,
    networkCode,
    timeoutKind,
  };
}
