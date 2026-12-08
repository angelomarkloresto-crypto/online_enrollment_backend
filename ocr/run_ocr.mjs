import { readFile } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";

const API_BASE_URL = "https://generativelanguage.googleapis.com/v1beta/models/";
const DEFAULT_MODEL = "gemini-3.1-flash-lite";
const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
const MAX_INLINE_REQUEST_BYTES = 20 * 1024 * 1024;
const REQUEST_TIMEOUT_MS = 300000;
const PROXY_REQUEST_TIMEOUT_MS = 65000;
const PROVIDER_ERROR_STATUSES = new Set([
  "ABORTED",
  "ALREADY_EXISTS",
  "CANCELLED",
  "DATA_LOSS",
  "DEADLINE_EXCEEDED",
  "FAILED_PRECONDITION",
  "INTERNAL",
  "INVALID_ARGUMENT",
  "NOT_FOUND",
  "OUT_OF_RANGE",
  "PERMISSION_DENIED",
  "RESOURCE_EXHAUSTED",
  "UNAUTHENTICATED",
  "UNAVAILABLE",
  "UNIMPLEMENTED",
  "UNKNOWN"
]);
const PROVIDER_ERROR_REASONS = new Set([
  "precondition_unclassified",
  "unsupported_location"
]);
const PROXY_ERROR_CATEGORIES = new Set([
  "api_key_missing",
  "authentication_error",
  "configuration_error",
  "invalid_ocr_result",
  "invalid_provider_response",
  "invalid_request",
  "network_error",
  "provider_error",
  "rate_limited",
  "unsupported_image_format",
  "upstream_timeout"
]);
const PROXY_ERROR_MESSAGES = new Set([
  "GEMINI_API_KEY_MISSING",
  "GEMINI_PROVIDER_FAILURE",
  "GEMINI_RATE_LIMITED",
  "GEMINI_RESPONSE_INVALID",
  "OCR_IMAGE_UNSUPPORTED",
  "OCR_PROXY_CONFIGURATION_ERROR",
  "OCR_PROXY_FAILURE",
  "OCR_REQUEST_INVALID",
  "PROXY_AUTHENTICATION_FAILED",
  "PROXY_SECRET_MISSING_OR_INVALID",
  "SUPABASE_URL_MISSING",
  "UPSTREAM_NETWORK_FAILURE",
  "UPSTREAM_REQUEST_TIMEOUT"
]);

const EXTRACTION_PROMPT = [
  "Read the attached document image. Transcribe all visible text faithfully into recognized_text, preserving headings and table rows in Markdown.",
  "Do not infer, correct, complete, or guess any name, learner number, suffix, or grade. Return null for every absent or unreadable field.",
  "Set image_readable to false and recognized_text to null if the image is not readable enough to transcribe. Otherwise set image_readable to true.",
  "Extract first_name, middle_name, last_name, suffix, and lrn only when directly visible and labeled on the document.",
  "For report cards, average_grade must copy only a visible value explicitly labeled General Average or Average Grade. If both First and Second Semester values are present, use the Second Semester value; otherwise use the First Semester value. Return the grade as a string without a percent sign.",
  "Return only the JSON object required by the response schema."
].join(" ");

const RESPONSE_SCHEMA = {
  type: "OBJECT",
  properties: {
    image_readable: {
      type: "BOOLEAN",
      description: "Whether the image text can be read well enough to transcribe."
    },
    recognized_text: {
      type: "STRING",
      nullable: true,
      description: "Faithful transcription of all readable image text, or null when unreadable."
    },
    first_name: { type: "STRING", nullable: true },
    middle_name: { type: "STRING", nullable: true },
    last_name: { type: "STRING", nullable: true },
    suffix: { type: "STRING", nullable: true },
    lrn: { type: "STRING", nullable: true },
    average_grade: { type: "STRING", nullable: true }
  },
  required: [
    "image_readable",
    "recognized_text",
    "first_name",
    "middle_name",
    "last_name",
    "suffix",
    "lrn",
    "average_grade"
  ]
};

class GeminiOcrFailure extends Error {
  constructor(
    category,
    httpStatus = null,
    timeoutKind = null,
    providerError = {},
    proxyErrorMessage = null
  ) {
    super(category);
    this.category = category;
    this.httpStatus = httpStatus;
    this.timeoutKind = timeoutKind;
    this.providerCode = providerError.code ?? null;
    this.providerStatus = providerError.status ?? null;
    this.providerReason = PROVIDER_ERROR_REASONS.has(providerError.reason)
      ? providerError.reason
      : null;
    this.proxyErrorMessage = PROXY_ERROR_MESSAGES.has(proxyErrorMessage)
      ? proxyErrorMessage
      : null;
  }
}

function classifyProviderErrorReason(providerError, status) {
  if (status !== "FAILED_PRECONDITION") {
    return null;
  }

  const message = providerError.message;
  if (typeof message !== "string" || message.length > 160) {
    return "precondition_unclassified";
  }

  const normalizedMessage = message
    .trim()
    .replace(/\s+/g, " ")
    .replace(/[.!?]+$/, "")
    .toLowerCase();

  return normalizedMessage === "user location is not supported for the api use"
    ? "unsupported_location"
    : "precondition_unclassified";
}

function getProviderErrorDiagnostics(providerError) {
  if (!providerError || typeof providerError !== "object" || Array.isArray(providerError)) {
    return {};
  }

  const rawCode = providerError.code;
  const code = typeof rawCode === "string" && /^[0-9]{1,9}$/.test(rawCode)
    ? Number(rawCode)
    : rawCode;
  const status = typeof providerError.status === "string"
    && PROVIDER_ERROR_STATUSES.has(providerError.status)
      ? providerError.status
      : null;

  return {
    code: Number.isInteger(code) && code > 0 && code <= 999999999 ? code : null,
    status,
    reason: classifyProviderErrorReason(providerError, status)
  };
}

function detectImageMimeType(imagePath, imageBytes) {
  const extension = path.extname(imagePath).toLowerCase();
  const isJpeg = imageBytes.length >= 3
    && imageBytes[0] === 0xff
    && imageBytes[1] === 0xd8
    && imageBytes[2] === 0xff;
  const isPng = imageBytes.length >= 8
    && imageBytes.subarray(0, 8).equals(
      Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]),
    );

  if (extension === ".jpg" && isJpeg) return "image/jpeg";
  if (extension === ".png" && isPng) return "image/png";
  return null;
}

function isOptionalString(value) {
  return value === null || typeof value === "string";
}

function parseStructuredResult(value) {
  if (
    !value
    || typeof value !== "object"
    || Array.isArray(value)
    || typeof value.image_readable !== "boolean"
    || !isOptionalString(value.recognized_text)
  ) {
    throw new GeminiOcrFailure("invalid_provider_response");
  }

  for (const field of [
    "first_name",
    "middle_name",
    "last_name",
    "suffix",
    "lrn",
    "average_grade"
  ]) {
    if (!Object.hasOwn(value, field) || !isOptionalString(value[field])) {
      throw new GeminiOcrFailure("invalid_provider_response");
    }
  }

  if (
    !value.image_readable
    || typeof value.recognized_text !== "string"
    || value.recognized_text.trim() === ""
  ) {
    throw new GeminiOcrFailure("invalid_ocr_result");
  }

  return {
    text: value.recognized_text,
    extractedData: {
      first_name: value.first_name,
      middle_name: value.middle_name,
      last_name: value.last_name,
      suffix: value.suffix,
      lrn: value.lrn,
      average_grade: value.average_grade
    }
  };
}

function failurePayload(error) {
  const failure = error instanceof GeminiOcrFailure
    ? error
    : new GeminiOcrFailure("network_error");

  return {
    success: false,
    message: "Gemini OCR request failed.",
    error_category: failure.category,
    http_status: failure.httpStatus,
    timeout_kind: failure.timeoutKind,
    provider_code: failure.providerCode,
    provider_status: failure.providerStatus,
    provider_reason: failure.providerReason,
    proxy_error_message: failure.proxyErrorMessage
  };
}

function validateProxyImageUrl(imageUrl) {
  if (typeof imageUrl !== "string" || imageUrl.length > 8192) {
    return false;
  }
  try {
    const parsedUrl = new URL(imageUrl);
    const query = [...parsedUrl.searchParams.keys()];
    return parsedUrl.protocol === "https:"
      && parsedUrl.username === ""
      && parsedUrl.password === ""
      && parsedUrl.hash === ""
      && /^\/storage\/v1\/object\/sign\/ocr-temp\/pending\/[a-f0-9]{32}\.(jpg|png)$/i
        .test(parsedUrl.pathname)
      && query.length === 1
      && query[0] === "token"
      && parsedUrl.searchParams.get("token")?.length > 0;
  } catch {
    return false;
  }
}

function getProxyProviderDiagnostics(payload) {
  const rawCode = payload?.provider_code;
  const code = typeof rawCode === "string" && /^[0-9]{1,9}$/.test(rawCode)
    ? Number(rawCode)
    : rawCode;
  const status = typeof payload?.provider_status === "string"
    && PROVIDER_ERROR_STATUSES.has(payload.provider_status)
      ? payload.provider_status
      : null;

  return {
    code: Number.isInteger(code) && code > 0 && code <= 999999999 ? code : null,
    status,
    reason: PROVIDER_ERROR_REASONS.has(payload?.provider_reason)
      ? payload.provider_reason
      : null
  };
}

export async function performOcr({
  imagePath,
  apiKey = process.env.GEMINI_API_KEY,
  model = process.env.GEMINI_MODEL || DEFAULT_MODEL,
  proxyUrl = process.env.GEMINI_OCR_PROXY_URL,
  proxySecret = process.env.GEMINI_OCR_PROXY_SECRET,
  imageUrl = process.env.GEMINI_OCR_IMAGE_URL,
  fetchImplementation = fetch,
  timeoutMs
} = {}) {
  try {
    const proxyConfigured = [proxyUrl, proxySecret, imageUrl].some(
      (value) => typeof value === "string" && value.trim() !== ""
    );
    let endpoint;
    let requestHeaders;
    let requestBody;

    if (proxyConfigured) {
      if (typeof proxyUrl !== "string"
        || typeof proxySecret !== "string"
        || !/^[A-Za-z0-9._~-]{32,256}$/.test(proxySecret)
        || typeof model !== "string"
        || !/^[A-Za-z0-9._-]{1,128}$/.test(model)
        || !validateProxyImageUrl(imageUrl)) {
        throw new GeminiOcrFailure("invalid_request");
      }

      let parsedProxyUrl;
      try {
        parsedProxyUrl = new URL(proxyUrl);
      } catch {
        throw new GeminiOcrFailure("invalid_request");
      }
      if (parsedProxyUrl.protocol !== "https:"
        || parsedProxyUrl.username !== ""
        || parsedProxyUrl.password !== ""
        || parsedProxyUrl.pathname !== "/api/gemini-ocr-proxy"
        || parsedProxyUrl.search !== ""
        || parsedProxyUrl.hash !== "") {
        throw new GeminiOcrFailure("invalid_request");
      }

      endpoint = proxyUrl;
      requestHeaders = {
        "content-type": "application/json",
        authorization: `Bearer ${proxySecret}`
      };
      requestBody = JSON.stringify({ image_url: imageUrl, model });
    } else {
      if (!imagePath || typeof imagePath !== "string") {
        throw new GeminiOcrFailure("invalid_request");
      }
      if (typeof apiKey !== "string" || apiKey.trim() === "") {
        throw new GeminiOcrFailure("api_key_missing");
      }
      if (typeof model !== "string" || !/^[A-Za-z0-9._-]{1,128}$/.test(model)) {
        throw new GeminiOcrFailure("invalid_request");
      }

      let imageBytes;
      try {
        imageBytes = await readFile(imagePath);
      } catch {
        throw new GeminiOcrFailure("invalid_request");
      }
      if (imageBytes.length === 0 || imageBytes.length > MAX_IMAGE_BYTES) {
        throw new GeminiOcrFailure("invalid_request");
      }

      const mimeType = detectImageMimeType(imagePath, imageBytes);
      if (mimeType === null) {
        throw new GeminiOcrFailure("unsupported_image_format");
      }

      requestBody = JSON.stringify({
        contents: [{
          parts: [
            { text: EXTRACTION_PROMPT },
            {
              inlineData: {
                mimeType,
                data: imageBytes.toString("base64")
              }
            }
          ]
        }],
        generationConfig: {
          responseMimeType: "application/json",
          responseSchema: RESPONSE_SCHEMA,
          maxOutputTokens: 8192
        }
      });
      if (Buffer.byteLength(requestBody, "utf8") > MAX_INLINE_REQUEST_BYTES) {
        throw new GeminiOcrFailure("invalid_request");
      }

      endpoint = `${API_BASE_URL}${encodeURIComponent(model)}:generateContent`;
      requestHeaders = {
        "content-type": "application/json",
        "x-goog-api-key": apiKey.trim()
      };
    }

    const requestTimeoutMs = timeoutMs
      ?? (proxyConfigured ? PROXY_REQUEST_TIMEOUT_MS : REQUEST_TIMEOUT_MS);
    const controller = new AbortController();
    const timeout = setTimeout(() => {
      controller.abort(new DOMException("Gemini request timed out.", "TimeoutError"));
    }, requestTimeoutMs);

    try {
      let response;
      try {
        response = await fetchImplementation(endpoint, {
          method: "POST",
          headers: requestHeaders,
          body: requestBody,
          signal: controller.signal
        });
      } catch (error) {
        if (controller.signal.aborted || error?.name === "TimeoutError") {
          throw new GeminiOcrFailure("upstream_timeout", null, "request_timeout");
        }
        throw new GeminiOcrFailure("network_error");
      }

      if (!response.ok) {
        if (proxyConfigured) {
          let proxyError = null;
          try {
            proxyError = await response.json();
          } catch {
            proxyError = null;
          }
          if (controller.signal.aborted) {
            throw new GeminiOcrFailure("upstream_timeout", null, "request_timeout");
          }
          const providerDiagnostics = getProxyProviderDiagnostics(proxyError);
          const category = PROXY_ERROR_CATEGORIES.has(proxyError?.error_category)
            ? proxyError.error_category
            : "provider_error";
          const httpStatus = Number.isInteger(proxyError?.http_status)
            && proxyError.http_status >= 100
            && proxyError.http_status <= 599
              ? proxyError.http_status
              : response.status;
          const timeoutKind = proxyError?.timeout_kind === "request_timeout"
            ? "request_timeout"
            : null;
          const proxyErrorMessage = PROXY_ERROR_MESSAGES.has(proxyError?.error_message)
            ? proxyError.error_message
            : null;
          throw new GeminiOcrFailure(
            category,
            httpStatus,
            timeoutKind,
            providerDiagnostics,
            proxyErrorMessage
          );
        }

        let providerError = null;
        try {
          const errorResponse = await response.json();
          providerError = errorResponse?.error ?? null;
        } catch {
          providerError = null;
        }
        const providerDiagnostics = getProviderErrorDiagnostics(providerError);

        if (response.status === 401 || response.status === 403) {
          throw new GeminiOcrFailure(
            "authentication_error",
            response.status,
            null,
            providerDiagnostics
          );
        }
        if (response.status === 429) {
          throw new GeminiOcrFailure(
            "rate_limited",
            response.status,
            null,
            providerDiagnostics
          );
        }
        if (response.status === 408 || response.status === 504) {
          throw new GeminiOcrFailure(
            "upstream_timeout",
            response.status,
            "request_timeout",
            providerDiagnostics
          );
        }
        if (response.status >= 500) {
          throw new GeminiOcrFailure(
            "provider_error",
            response.status,
            null,
            providerDiagnostics
          );
        }
        throw new GeminiOcrFailure(
          "invalid_request",
          response.status,
          null,
          providerDiagnostics
        );
      }

      let providerResponse;
      try {
        providerResponse = await response.json();
      } catch {
        if (controller.signal.aborted) {
          throw new GeminiOcrFailure("upstream_timeout", null, "request_timeout");
        }
        throw new GeminiOcrFailure("invalid_provider_response", response.status);
      }

      const candidate = providerResponse?.candidates?.[0];
      if (
        candidate?.finishReason
        && candidate.finishReason !== "STOP"
      ) {
        throw new GeminiOcrFailure("invalid_provider_response", response.status);
      }
      const responseText = Array.isArray(candidate?.content?.parts)
        ? candidate.content.parts
          .filter((part) => part?.thought !== true)
          .map((part) => typeof part?.text === "string" ? part.text : "")
          .join("")
        : "";
      if (responseText.trim() === "") {
        throw new GeminiOcrFailure("invalid_provider_response", response.status);
      }

      let structured;
      try {
        structured = JSON.parse(responseText);
      } catch {
        throw new GeminiOcrFailure("invalid_provider_response", response.status);
      }
      const parsed = parseStructuredResult(structured);

      return {
        success: true,
        pages: [{ text: parsed.text }],
        text: parsed.text,
        structured_data: parsed.extractedData
      };
    } finally {
      clearTimeout(timeout);
    }
  } catch (error) {
    return failurePayload(error);
  }
}

async function writeJson(payload) {
  await new Promise((resolve, reject) => {
    process.stdout.write(`${JSON.stringify(payload)}\n`, (error) => {
      if (error) reject(error);
      else resolve();
    });
  });
}

async function main() {
  const payload = await performOcr({ imagePath: process.argv[2] });
  if (payload.success !== true) {
    process.stderr.write(`GEMINI_DIAG:${payload.error_category}\n`);
    process.exitCode = 1;
  }
  await writeJson(payload);
}

if (
  process.argv[1]
  && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)
) {
  main().catch(() => {
    process.stderr.write("GEMINI_DIAG:runner_output_failed\n");
    process.exitCode = 1;
  });
}
