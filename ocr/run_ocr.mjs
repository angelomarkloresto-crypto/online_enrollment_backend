import { createRequire } from "node:module";
import path from "node:path";
import {
  classifyPaddleOcrFailure,
  createPaddleOcrFetchTracker,
} from "./paddleocr_diagnostics.mjs";

const require = createRequire(
  new URL("./package.json", import.meta.url),
);

class PaddleOCRFailure extends Error {
  constructor(category) {
    super(category);
    this.category = category;
  }
}

function failureCategory(error) {
  if (error instanceof PaddleOCRFailure) {
    return error.category;
  }
  return "ocr_execution_failed";
}

async function performOcr() {
  const imagePath = process.argv[2];
  const token = process.env.PADDLEOCR_ACCESS_TOKEN;
  let client = null;
  let result = null;
  let stage = "input_validation";
  let errorCategory = null;
  let upstreamDiagnostics = {
    httpStatus: null,
    providerCode: null,
    networkCode: null,
    timeoutKind: null,
    requestPhase: null,
    retryCount: 0,
    errorName: null,
    errorCode: null,
    errorMessage: null,
    causeName: null,
    causeCode: null,
    causeMessage: null,
  };
  const fetchTracker = createPaddleOcrFetchTracker();

  try {
    if (!imagePath) {
      throw new PaddleOCRFailure("invalid_ocr_result");
    }
    if (!token || token.trim() === "") {
      throw new PaddleOCRFailure("token_missing");
    }

    stage = "sdk_initialization";
    try {
      const { PaddleOCRClient } = require("@paddleocr/api-sdk");
      client = new PaddleOCRClient({
        token,
        requestTimeout: 300000,
        pollTimeout: 600000,
        fetch: fetchTracker.fetch,
      });
    } catch {
      throw new PaddleOCRFailure("sdk_initialization_failed");
    }

    stage = "upstream_request";
    const response = await client.parseDocument({
      filePath: path.resolve(imagePath),
      model: "PaddleOCR-VL-1.6",
    });
    if (
      !response ||
      !Array.isArray(response.pages) ||
      response.pages.length === 0 ||
      response.pages.some((page) => !page || typeof page !== "object" || Array.isArray(page))
    ) {
      throw new PaddleOCRFailure("invalid_ocr_result");
    }

    const pages = (response.pages ?? []).map((page) => ({
      text: page?.markdownText ?? "",
    }));
    if (pages.some((page) => typeof page.text !== "string")) {
      throw new PaddleOCRFailure("invalid_ocr_result");
    }
    const text = pages.map((page) => page.text).join("\n\n");
    if (text.trim() === "") {
      throw new PaddleOCRFailure("invalid_ocr_result");
    }
    result = {
      success: true,
      pages,
      text,
    };
  } catch (error) {
    if (error instanceof PaddleOCRFailure) {
      errorCategory = failureCategory(error);
    } else if (stage === "upstream_request") {
      upstreamDiagnostics = classifyPaddleOcrFailure(
        error,
        fetchTracker.diagnostics,
      );
      upstreamDiagnostics.requestPhase =
        fetchTracker.diagnostics.requestPhase;
      upstreamDiagnostics.retryCount = fetchTracker.diagnostics.retryCount;
      upstreamDiagnostics.errorName = fetchTracker.diagnostics.errorName;
      upstreamDiagnostics.errorCode = fetchTracker.diagnostics.errorCode;
      upstreamDiagnostics.errorMessage = fetchTracker.diagnostics.errorMessage;
      upstreamDiagnostics.causeName = fetchTracker.diagnostics.causeName;
      upstreamDiagnostics.causeCode = fetchTracker.diagnostics.causeCode;
      upstreamDiagnostics.causeMessage = fetchTracker.diagnostics.causeMessage;
      errorCategory = upstreamDiagnostics.category;
    } else {
      errorCategory = failureCategory(error);
    }
  }

  if (client && typeof client.close === "function") {
    try {
      await client.close();
    } catch {
      if (errorCategory === null) {
        errorCategory = "sdk_close_failed";
      }
    }
  }

  if (errorCategory !== null) {
    return {
      success: false,
      message: "PaddleOCR request failed.",
      error_category: errorCategory,
      http_status: upstreamDiagnostics.httpStatus,
      provider_code: upstreamDiagnostics.providerCode,
      network_code: upstreamDiagnostics.networkCode,
      timeout_kind: upstreamDiagnostics.timeoutKind,
      request_phase: upstreamDiagnostics.requestPhase,
      retry_count: upstreamDiagnostics.retryCount,
      network_error_name: upstreamDiagnostics.errorName,
      network_error_code: upstreamDiagnostics.errorCode,
      network_error_message: upstreamDiagnostics.errorMessage,
      network_cause_name: upstreamDiagnostics.causeName,
      network_cause_code: upstreamDiagnostics.causeCode,
      network_cause_message: upstreamDiagnostics.causeMessage,
    };
  }

  return result;
}

async function writeJson(payload) {
  const output = `${JSON.stringify(payload)}\n`;
  await new Promise((resolve, reject) => {
    process.stdout.write(output, (error) => {
      if (error) {
        reject(error);
      } else {
        resolve();
      }
    });
  });
}

async function main() {
  let payload;
  try {
    payload = await performOcr();
  } catch {
    payload = {
      success: false,
      message: "PaddleOCR request failed.",
      error_category: "ocr_execution_failed",
    };
  }
  if (payload.success !== true) {
    process.stderr.write(`PADDLEOCR_DIAG:${payload.error_category}\n`);
    process.exitCode = 1;
  }
  await writeJson(payload);
}

main().catch(() => {
  process.stderr.write("PADDLEOCR_DIAG:runner_output_failed\n");
  process.exitCode = 1;
});
