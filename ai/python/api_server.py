import hmac
import json
import os
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

from ai_engine import OPENROUTER_API_KEY, generate_reply


MAX_BODY_BYTES = 65536
MAX_MESSAGE_LENGTH = 2000
API_TOKEN = os.getenv("PYTHON_AI_API_TOKEN", "").strip()


class Handler(BaseHTTPRequestHandler):
    def respond(self, status, payload):
        body = json.dumps(payload, ensure_ascii=False).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/healthz":
            self.respond(200, {"status": "ok"})
            return
        self.respond(404, {"success": False, "message": "Not found."})

    def do_POST(self):
        if self.path != "/chat":
            self.respond(404, {"success": False, "message": "Not found."})
            return

        authorization = self.headers.get("Authorization", "")
        supplied_token = authorization[7:] if authorization.startswith("Bearer ") else ""
        if not hmac.compare_digest(supplied_token, API_TOKEN):
            self.respond(401, {"success": False, "message": "Unauthorized."})
            return

        if self.headers.get_content_type() != "application/json":
            self.respond(415, {"success": False, "message": "Expected a JSON request."})
            return

        try:
            content_length = int(self.headers.get("Content-Length", "0"))
        except ValueError:
            self.respond(400, {"success": False, "message": "Invalid request length."})
            return
        if content_length < 1 or content_length > MAX_BODY_BYTES:
            self.respond(413, {"success": False, "message": "Request is empty or too large."})
            return

        try:
            payload = json.loads(self.rfile.read(content_length))
        except (json.JSONDecodeError, UnicodeDecodeError):
            self.respond(400, {"success": False, "message": "Invalid JSON request."})
            return

        message = payload.get("message") if isinstance(payload, dict) else None
        if not isinstance(message, str) or not message.strip():
            self.respond(400, {"success": False, "message": "Message is required."})
            return
        if len(message) > MAX_MESSAGE_LENGTH:
            self.respond(400, {"success": False, "message": "Message is too long."})
            return

        result = generate_reply(message.strip())
        status = 200 if result.get("success") else int(result.get("code", 502))
        self.respond(status, result)

    def log_message(self, format_string, *args):
        super().log_message(format_string, *args)


def main():
    if not API_TOKEN:
        raise RuntimeError("PYTHON_AI_API_TOKEN must be configured.")
    if not OPENROUTER_API_KEY:
        raise RuntimeError("OPENROUTER_API_KEY must be configured.")

    port = int(os.getenv("PORT", "10000"))
    server = ThreadingHTTPServer(("0.0.0.0", port), Handler)
    server.serve_forever()


if __name__ == "__main__":
    main()
