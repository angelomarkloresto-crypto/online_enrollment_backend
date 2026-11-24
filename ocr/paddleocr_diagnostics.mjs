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

export function createPaddleOcrFetchTracker(fetchImplementation = fetch) {
  const diagnostics = {
    httpStatus: null,
    providerCode: null,
    networkCode: null,
  };

  const trackedFetch = async (...args) => {
    try {
      const response = await fetchImplementation(...args);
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
      diagnostics.networkCode = findNetworkCode(error);
      throw error;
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
  };
}
