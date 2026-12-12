import requests
import json
import logging
import sys
import os

os.environ.setdefault("PYTHONUTF8", "1")

from prompt_builder import build_system_prompt

logger = logging.getLogger("hirumi.openrouter")


def emit_json(payload):
    text = json.dumps(payload, ensure_ascii=False)
    try:
        sys.stdout.buffer.write(text.encode("utf-8") + b"\n")
    except Exception:
        sys.stdout.write(text + "\n")

# ===========================
# CONFIGURATION
# ===========================

base_dir = os.path.dirname(os.path.abspath(__file__))

def load_local_env():
    env_path = os.path.join(base_dir, ".env")
    if not os.path.isfile(env_path):
        return
    try:
        with open(env_path, "r", encoding="utf-8") as env_file:
            for line in env_file:
                line = line.strip()
                if not line or line.startswith("#") or "=" not in line:
                    continue
                name, value = line.split("=", 1)
                name = name.strip()
                value = value.strip().strip('"').strip("'")
                if name and value and not os.getenv(name):
                    os.environ[name] = value
    except OSError:
        pass

load_local_env()

OPENROUTER_API_KEY = os.getenv("OPENROUTER_API_KEY", "").strip()
MODEL = os.getenv("OPENROUTER_MODEL", "openrouter/auto").strip()

URL = "https://openrouter.ai/api/v1/chat/completions"

# ===========================
# LOAD SYSTEM PROMPT
# ===========================

try:
    system_prompt = build_system_prompt()
except Exception:
    prompt_file = os.path.join(base_dir, "system_prompt.txt")
    with open(prompt_file, "r", encoding="utf-8") as f:
        system_prompt = f.read()

def generate_reply(user_message):
    if not user_message:
        return {"success": False, "message": "No message received."}

    if not OPENROUTER_API_KEY:
        return {
            "success": False,
            "message": "Hirumi is not configured. Set OPENROUTER_API_KEY on the server."
        }

    payload = {
        "model": MODEL,
        "messages": [
            {"role": "system", "content": system_prompt},
            {"role": "user", "content": user_message}
        ],
        "temperature": 0.5,
        "max_tokens": 600
    }
    headers = {
        "Authorization": f"Bearer {OPENROUTER_API_KEY}",
        "Content-Type": "application/json"
    }

    try:
        response = requests.post(URL, headers=headers, json=payload, timeout=60)
        status_code = response.status_code
        if status_code < 200 or status_code >= 300:
            try:
                data = response.json()
            except requests.exceptions.JSONDecodeError:
                data = {}

            provider_error = data.get("error", {}) if isinstance(data, dict) else {}
            if not isinstance(provider_error, dict):
                provider_error = {}
            log_openrouter_429(
                response,
                provider_error,
                user_message,
            )
            metadata = provider_error.get("metadata", {})
            provider_message = metadata.get("raw", "") if isinstance(metadata, dict) else ""
            if status_code == 429 or provider_error.get("code") == 429:
                return {
                    "success": False,
                    "code": 429,
                    "message": "Hirumi's AI provider is temporarily rate-limited. Please try again shortly.",
                    "detail": provider_message
                }
            return {
                "success": False,
                "message": provider_error.get("message", "The AI provider returned an error."),
                "code": status_code if status_code >= 400 else 502
            }

        try:
            data = response.json()
        except requests.exceptions.JSONDecodeError:
            return {
                "success": False,
                "message": "The AI provider returned an invalid response.",
                "code": 502
            }

        if not isinstance(data, dict) or "choices" not in data:
            provider_error = data.get("error", {}) if isinstance(data, dict) else {}
            if not isinstance(provider_error, dict):
                provider_error = {}
            log_openrouter_429(
                response,
                provider_error,
                user_message,
            )
            metadata = provider_error.get("metadata", {})
            provider_message = metadata.get("raw", "") if isinstance(metadata, dict) else ""
            if provider_error.get("code") == 429:
                return {
                    "success": False,
                    "code": 429,
                    "message": "Hirumi's AI provider is temporarily rate-limited. Please try again shortly.",
                    "detail": provider_message
                }
            return {
                "success": False,
                "message": provider_error.get("message", "The AI provider returned an error."),
                "code": 502
            }

        reply = data["choices"][0]["message"]["content"]
        if not isinstance(reply, str) or not reply.strip():
            raise ValueError("The AI provider returned an invalid response.")

        return {
            "success": True,
            "reply": reply
        }
    except requests.RequestException:
        return {
            "success": False,
            "message": "Hirumi could not reach the AI provider.",
            "code": 502
        }
    except (KeyError, IndexError, TypeError, ValueError):
        return {
            "success": False,
            "message": "The AI provider returned an invalid response.",
            "code": 502
        }


def sanitize_provider_text(text, user_message):
    if not isinstance(text, str):
        return None
    sanitized = text
    if user_message:
        sanitized = sanitized.replace(user_message, "[REDACTED]")
    if OPENROUTER_API_KEY:
        sanitized = sanitized.replace(OPENROUTER_API_KEY, "[REDACTED]")
    return sanitized


def log_openrouter_429(response, provider_error, user_message):
    if (
        response.status_code != 429
        and provider_error.get("code") != 429
    ):
        return
    metadata = provider_error.get("metadata")
    metadata = metadata if isinstance(metadata, dict) else {}
    request_id = (
        response.headers.get("x-request-id")
        or response.headers.get("request-id")
    )
    if not isinstance(request_id, str):
        request_id = None
    logger.error(json.dumps({
        "event": "openrouter_429",
        "http_status": response.status_code,
        "error_type": provider_error.get("type"),
        "error_code": provider_error.get("code"),
        "error_message": sanitize_provider_text(
            provider_error.get("message"),
            user_message,
        ),
        "provider_raw": sanitize_provider_text(
            metadata.get("raw"),
            user_message,
        ),
        "request_id": request_id,
    }, ensure_ascii=False))


def main():
    user_message = ""
    if len(sys.argv) >= 2:
        first = sys.argv[1]
        if os.path.exists(first):
            try:
                with open(first, "r", encoding="utf-8") as payload_file:
                    user_message = json.load(payload_file).get("message", "")
            except (OSError, ValueError, AttributeError):
                user_message = ""
        else:
            user_message = sys.argv[1]
    else:
        try:
            raw = sys.stdin.read()
            if raw:
                user_message = json.loads(raw).get("message", "")
        except (ValueError, AttributeError):
            user_message = ""

    emit_json(generate_reply(user_message))


if __name__ == "__main__":
    main()