import unittest
import json
from unittest.mock import patch

import ai_engine
import requests


class GenerateReplyTests(unittest.TestCase):
    @patch("ai_engine.requests.post")
    def test_invalid_reply_content_returns_safe_502(self, mock_post):
        response = mock_post.return_value
        response.status_code = 200
        invalid_responses = [
            {"choices": [{"message": {}}]},
            {"choices": [{"message": {"content": ""}}]},
            {"choices": [{"message": {"content": "   "}}]},
            {"choices": [{"message": {"content": None}}]},
            {"choices": [{"message": {"content": ["not", "text"]}}]},
        ]

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            for payload in invalid_responses:
                with self.subTest(payload=payload):
                    response.json.return_value = payload
                    result = ai_engine.generate_reply("Hello")

                    self.assertEqual(
                        {
                            "success": False,
                            "message": "The AI provider returned an invalid response.",
                            "code": 502,
                        },
                        result,
                    )

    @patch("ai_engine.requests.post")
    def test_non_empty_string_reply_is_returned(self, mock_post):
        response = mock_post.return_value
        response.status_code = 200
        response.json.return_value = {
            "choices": [{"message": {"content": "Hello there."}}]
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(
            {"success": True, "reply": "Hello there."},
            result,
        )
        call = mock_post.call_args
        self.assertEqual(
            "https://openrouter.ai/api/v1/chat/completions",
            call.args[0],
        )
        self.assertEqual(
            "Bearer test-token",
            call.kwargs["headers"]["Authorization"],
        )
        self.assertEqual("openrouter/auto", call.kwargs["json"]["model"])
        self.assertEqual(
            [
                {"role": "system", "content": ai_engine.system_prompt},
                {"role": "user", "content": "Hello"},
            ],
            call.kwargs["json"]["messages"],
        )

    @patch("ai_engine.requests.post")
    def test_http_429_with_choices_returns_rate_limit_error(self, mock_post):
        response = mock_post.return_value
        response.status_code = 429
        response.json.return_value = {
            "choices": [{"message": {"content": "This must not be accepted."}}]
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(
            {
                "success": False,
                "code": 429,
                "message": "Hirumi's AI provider is temporarily rate-limited. Please try again shortly.",
                "detail": "",
            },
            result,
        )

    @patch("ai_engine.logger.error")
    @patch("ai_engine.requests.post")
    def test_http_429_logs_sanitized_openrouter_diagnostics(
        self,
        mock_post,
        mock_log,
    ):
        response = mock_post.return_value
        response.status_code = 429
        response.headers = {
            "x-request-id": "req_openrouter_123",
        }
        response.json.return_value = {
            "error": {
                "type": "rate_limit_error",
                "code": "rate_limit_exceeded",
                "message": "Rate limited for student private message.",
                "metadata": {
                    "raw": "Provider raw error with test-token.",
                },
            },
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("student private message")

        self.assertEqual(429, result["code"])
        log_entry = json.loads(mock_log.call_args.args[0])
        self.assertEqual("openrouter_429", log_entry["event"])
        self.assertEqual(429, log_entry["http_status"])
        self.assertEqual("rate_limit_error", log_entry["error_type"])
        self.assertEqual("rate_limit_exceeded", log_entry["error_code"])
        self.assertEqual(
            "Rate limited for [REDACTED].",
            log_entry["error_message"],
        )
        self.assertEqual(
            "Provider raw error with [REDACTED].",
            log_entry["provider_raw"],
        )
        self.assertEqual("req_openrouter_123", log_entry["request_id"])
        serialized = json.dumps(log_entry)
        self.assertNotIn("test-token", serialized)
        self.assertNotIn("student private message", serialized)

    @patch("ai_engine.requests.post")
    def test_http_401_and_403_reject_choices_payloads(self, mock_post):
        response = mock_post.return_value
        response.json.return_value = {
            "choices": [{"message": {"content": "This must not be accepted."}}]
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            for status_code in (401, 403):
                with self.subTest(status_code=status_code):
                    response.status_code = status_code
                    result = ai_engine.generate_reply("Hello")

                    self.assertEqual(
                        {
                            "success": False,
                            "message": "The AI provider returned an error.",
                            "code": status_code,
                        },
                        result,
                    )

    @patch("ai_engine.requests.post")
    def test_http_500_and_503_reject_choices_payloads(self, mock_post):
        response = mock_post.return_value
        response.json.return_value = {
            "choices": [{"message": {"content": "This must not be accepted."}}]
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            for status_code in (500, 503):
                with self.subTest(status_code=status_code):
                    response.status_code = status_code
                    result = ai_engine.generate_reply("Hello")

                    self.assertEqual(
                        {
                            "success": False,
                            "message": "The AI provider returned an error.",
                            "code": status_code,
                        },
                        result,
                    )

    @patch("ai_engine.requests.post")
    def test_timeout_returns_safe_502(self, mock_post):
        mock_post.side_effect = requests.Timeout("request timed out")

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(60, mock_post.call_args.kwargs["timeout"])
        self.assertEqual(
            {
                "success": False,
                "message": "Hirumi could not reach the AI provider.",
                "code": 502,
            },
            result,
        )

    @patch("ai_engine.requests.post")
    def test_connection_error_returns_safe_502(self, mock_post):
        mock_post.side_effect = requests.ConnectionError("connection failed")

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(
            {
                "success": False,
                "message": "Hirumi could not reach the AI provider.",
                "code": 502,
            },
            result,
        )

    @patch("ai_engine.requests.post")
    def test_invalid_json_returns_safe_502(self, mock_post):
        response = mock_post.return_value
        response.status_code = 200
        response.json.side_effect = requests.exceptions.JSONDecodeError(
            "Invalid JSON", "", 0
        )

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(
            {
                "success": False,
                "message": "The AI provider returned an invalid response.",
                "code": 502,
            },
            result,
        )

    @patch("ai_engine.requests.post")
    def test_http_200_provider_error_code_429_remains_rate_limited(self, mock_post):
        response = mock_post.return_value
        response.status_code = 200
        response.json.return_value = {
            "error": {
                "code": 429,
                "metadata": {"raw": "rate limited"},
            }
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("Hello")

        self.assertEqual(
            {
                "success": False,
                "code": 429,
                "message": "Hirumi's AI provider is temporarily rate-limited. Please try again shortly.",
                "detail": "rate limited",
            },
            result,
        )

    @patch("ai_engine.logger.error")
    @patch("ai_engine.requests.post")
    def test_http_200_provider_error_429_logs_sanitized_diagnostics(
        self,
        mock_post,
        mock_log,
    ):
        response = mock_post.return_value
        response.status_code = 200
        response.headers = {
            "request-id": "req_openrouter_456",
        }
        response.json.return_value = {
            "error": {
                "type": "insufficient_quota",
                "code": 429,
                "message": "Quota exceeded for student private message.",
                "metadata": {
                    "raw": "Quota raw error with test-token.",
                },
            },
        }

        with patch.object(ai_engine, "OPENROUTER_API_KEY", "test-token"):
            result = ai_engine.generate_reply("student private message")

        self.assertEqual(429, result["code"])
        log_entry = json.loads(mock_log.call_args.args[0])
        self.assertEqual(200, log_entry["http_status"])
        self.assertEqual("insufficient_quota", log_entry["error_type"])
        self.assertEqual(429, log_entry["error_code"])
        self.assertEqual("req_openrouter_456", log_entry["request_id"])
        serialized = json.dumps(log_entry)
        self.assertNotIn("test-token", serialized)
        self.assertNotIn("student private message", serialized)


if __name__ == "__main__":
    unittest.main()
