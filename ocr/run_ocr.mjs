import { createRequire } from "node:module";
import path from "node:path";

const require = createRequire(
  new URL("./package.json", import.meta.url),
);

class PaddleOCRFailure extends Error {
  constructor(category) {
    super(category);
    this.category = category;
  }
}

function failureCategory(error, stage) {
  if (error instanceof PaddleOCRFailure) {
    return error.category;
  }
  if (stage === "upstream_request") {
    if (
      error?.name === "AbortError" ||
      error?.code === "ETIMEDOUT" ||
      error?.code === "ECONNABORTED"
    ) {
      return "upstream_timeout";
    }
    return "upstream_api_error";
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
    errorCategory = failureCategory(error, stage);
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
