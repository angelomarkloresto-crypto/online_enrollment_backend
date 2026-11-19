import { createRequire } from "node:module";
import path from "node:path";

const require = createRequire(
  new URL("../paddleocr-api-test/package.json", import.meta.url),
);
const { PaddleOCRClient } = require("@paddleocr/api-sdk");

async function main() {
  const imagePath = process.argv[2];

  if (!imagePath) {
    throw new Error("Image path is required.");
  }

  if (!process.env.PADDLEOCR_ACCESS_TOKEN) {
    throw new Error("PADDLEOCR_ACCESS_TOKEN is not configured.");
  }

  const client = new PaddleOCRClient({
    token: process.env.PADDLEOCR_ACCESS_TOKEN,
    requestTimeout: 300000,
    pollTimeout: 600000,
  });

  try {
    const result = await client.parseDocument({
      filePath: path.resolve(imagePath),
      model: "PaddleOCR-VL-1.6",
    });

    const pages = (result.pages ?? []).map((page) => ({
      text: page.markdownText ?? "",
    }));

    // JSON only: PHP will read this output.
    process.stdout.write(
      JSON.stringify({
        success: true,
        pages,
        text: pages.map((page) => page.text).join("\n\n"),
      })
    );
  } finally {
    if (typeof client.close === "function") {
      await client.close();
    }
  }
}

main().catch((error) => {
  process.stderr.write(`OCR error: ${error.message}\n`);
  process.exitCode = 1;
});
