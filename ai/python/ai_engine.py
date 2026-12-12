import requests
import json
import logging
import sys
import os
import random
import time
from email.utils import parsedate_to_datetime

os.environ.setdefault("PYTHONUTF8", "1")

from prompt_builder import build_system_prompt

logger = logging.getLogger("hirumi.openai")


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

OPENAI_API_KEY = os.getenv("OPENAI_API_KEY", "").strip()
MODEL = os.getenv("OPENAI_MODEL", "gpt-4o-mini").strip()

URL = "https://api.openai.com/v1/chat/completions"
MAX_ATTEMPTS = 3
REQUEST_TIMEOUT_SECONDS = 20
MAX_RETRY_DELAY_SECONDS = 8
TRANSIENT_STATUS_CODES = {429, 500, 502, 503}
NON_RETRYABLE_429_CODES = {
    "billing_hard_limit_reached",
    "insufficient_quota",
}

# ===========================
# LOAD SYSTEM PROMPT
# ===========================

try:
    system_prompt = build_system_prompt()
except Exception:
    prompt_file = os.path.join(base_dir, "system_prompt.txt")
    with open(prompt_file, "r", encoding="utf-8") as f:
        system_prompt = f.read()

def parse_retry_after(response):
    if response is None:
        return None
    retry_after = response.headers.get("Retry-After")
    if not retry_after:
        return None
    try:
        return min(MAX_RETRY_DELAY_SECONDS, max(0.0, float(retry_after)))
    except ValueError:
        try:
            retry_at = parsedate_to_datetime(retry_after)
            if retry_at is None:
                return None
            return min(
                MAX_RETRY_DELAY_SECONDS,
                max(0.0, retry_at.timestamp() - time.time()),
            )
        except (TypeError, ValueError, OverflowError):
            return None


def is_retryable_provider_error(status_code, provider_error):
    if status_code not in TRANSIENT_STATUS_CODES:
        return False
    if status_code != 429:
        return True
    error_code = provider_error.get("code")
    error_type = provider_error.get("type")
    return (
        error_code not in NON_RETRYABLE_429_CODES
        and error_type not in NON_RETRYABLE_429_CODES
    )


def retry_delay(attempt, response):
    retry_after = parse_retry_after(response)
    if retry_after is not None:
        return retry_after
    return min(
        MAX_RETRY_DELAY_SECONDS,
        (2 ** (attempt - 1)) + random.uniform(0, 0.25),
    )


def provider_error_details(data):
    if not isinstance(data, dict):
        return {}
    provider_error = data.get("error", {})
    return provider_error if isinstance(provider_error, dict) else {}


def sanitize_provider_message(message, user_message):
    if not isinstance(message, str):
        return None
    sanitized = message
    if user_message:
        sanitized = sanitized.replace(user_message, "[REDACTED]")
    if OPENAI_API_KEY:
        sanitized = sanitized.replace(OPENAI_API_KEY, "[REDACTED]")
    return sanitized


def log_provider_429(response, provider_error, user_message, attempt):
    request_id = (
        response.headers.get("x-request-id")
        or response.headers.get("request-id")
    )
    logger.error(json.dumps({
        "event": "openai_429",
        "http_status": response.status_code,
        "error_type": provider_error.get("type"),
        "error_code": provider_error.get("code"),
        "error_message": sanitize_provider_message(
            provider_error.get("message"),
            user_message,
        ),
        "request_id": request_id,
        "attempt": attempt,
    }, ensure_ascii=False))


def temporary_provider_failure(status_code):
    message = "Hirumi's AI provider is temporarily unavailable. Please try again shortly."
    if status_code == 429:
        message = "Hirumi's AI provider is temporarily rate-limited. Please try again shortly."
    return {
        "success": False,
        "message": message,
        "code": status_code,
    }


def generate_reply(user_message):
    if not user_message:
        return {"success": False, "message": "No message received."}

    if not OPENAI_API_KEY:
        return {
            "success": False,
            "message": "Hirumi is not configured. Set OPENAI_API_KEY on the server."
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
        "Authorization": f"Bearer {OPENAI_API_KEY}",
        "Content-Type": "application/json"
    }

    for attempt in range(1, MAX_ATTEMPTS + 1):
        try:
            response = requests.post(
                URL,
                headers=headers,
                json=payload,
                timeout=REQUEST_TIMEOUT_SECONDS,
            )
        except requests.Timeout:
            if attempt < MAX_ATTEMPTS:
                time.sleep(retry_delay(attempt, response=None))
                continue
            return {
                "success": False,
                "message": "Hirumi's AI provider is temporarily unavailable. Please try again shortly.",
                "code": 502,
            }
        except requests.RequestException:
            if attempt < MAX_ATTEMPTS:
                time.sleep(retry_delay(attempt, response=None))
                continue
            return {
                "success": False,
                "message": "Hirumi could not reach the AI provider.",
                "code": 502,
            }

        status_code = response.status_code
        if status_code < 200 or status_code >= 300:
            try:
                data = response.json()
            except (requests.exceptions.JSONDecodeError, ValueError):
                data = {}

            provider_error = provider_error_details(data)
            if status_code == 429:
                log_provider_429(
                    response,
                    provider_error,
                    user_message,
                    attempt,
                )
            if status_code in (401, 403):
                return {
                    "success": False,
                    "message": "Hirumi's AI provider authentication failed. Please contact support.",
                    "code": status_code,
                }

            if (
                is_retryable_provider_error(status_code, provider_error)
                and attempt < MAX_ATTEMPTS
            ):
                time.sleep(retry_delay(attempt, response))
                continue

            if status_code == 429:
                return temporary_provider_failure(status_code)
            if status_code in (500, 502, 503):
                return temporary_provider_failure(status_code)
            return {
                "success": False,
                "message": "The AI provider returned an error.",
                "code": status_code if status_code >= 400 else 502,
            }

        try:
            data = response.json()
            reply = data["choices"][0]["message"]["content"]
            if not isinstance(reply, str) or not reply.strip():
                raise ValueError
        except (requests.exceptions.JSONDecodeError, ValueError, KeyError,
                IndexError, TypeError):
            return {
                "success": False,
                "message": "The AI provider returned an invalid response.",
                "code": 502,
            }

        return {
            "success": True,
            "reply": reply,
        }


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