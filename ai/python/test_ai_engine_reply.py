import unittest
import json
from unittest.mock import patch

import ai_engine
import requests


def provider_response(status_code, payload, headers=None):
    response = requests.Response()
    response.status_code = status_code
    response._content = b"{}"
    response.headers.update(headers or {})
    response.json = lambda: payload
    return response


class GenerateReplyTests(unittest.TestCase):
    def setUp(self):
        self.key_patch = patch.object(ai_engine, "OPENAI_API_KEY", "test-openai-key")
        self.sleep_patch = patch.object(ai_engine.time, "sleep")
        self.random_patch = patch.object(ai_engine.random, "uniform", return_value=0)
        self.key_patch.start()
        self.sleep_patch.start()
        self.random_patch.start()

    def tearDown(self):
        self.random_patch.stop()
        self.sleep_patch.stop()
        self.key_patch.stop()

    @patch("ai_engine.requests.post")
    def test_successful_openai_response_uses_official_endpoint(self, mock_post):
        mock_post.return_value = provider_response(
            200,
            {"choices": [{"message": {"content": "Hello there."}}]},
        )

        result = ai_engine.generate_reply("Hello")

        self.assertEqual({"success": True, "reply": "Hello there."}, result)
        mock_post.assert_called_once()
        call = mock_post.call_args
        self.assertEqual(
            "https://api.openai.com/v1/chat/completions",
            call.args[0],
        )
        self.assertEqual(
            "Bearer test-openai-key",
            call.kwargs["headers"]["Authorization"],
        )
        self.assertEqual("gpt-4o-mini", call.kwargs["json"]["model"])
        self.assertEqual(
            [{"role": "system", "content": ai_engine.system_prompt},
             {"role": "user", "content": "Hello"}],
            call.kwargs["json"]["messages"],
        )

    @patch("ai_engine.requests.post")
    def test_invalid_reply_content_returns_safe_502(self, mock_post):
        invalid_responses = [
            {"choices": [{"message": {}}]},
            {"choices": [{"message": {"content": ""}}]},
            {"choices": [{"message": {"content": "   "}}]},
            {"choices": [{"message": {"content": None}}]},
            {"choices": [{"message": {"content": ["not", "text"]}}]},
        ]

        for payload in invalid_responses:
            with self.subTest(payload=payload):
                mock_post.return_value = provider_response(200, payload)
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
    def test_provider_429_retries_with_retry_after_then_recovers(self, mock_post):
        rate_limited = provider_response(
            429,
            {
                "error": {
                    "code": "rate_limit_exceeded",
                    "type": "requests",
                },
            },
            {"Retry-After": "0"},
        )
        success = provider_response(
            200,
            {"choices": [{"message": {"content": "Recovered."}}]},
        )
        mock_post.side_effect = [rate_limited, success]

        result = ai_engine.generate_reply("Hello")

        self.assertEqual({"success": True, "reply": "Recovered."}, result)
        self.assertEqual(2, mock_post.call_count)
        ai_engine.time.sleep.assert_called_once_with(0)

    @patch("ai_engine.logger.error")
    @patch("ai_engine.requests.post")
    def test_rate_limit_exceeded_429_logs_sanitized_diagnostics(
        self,
        mock_post,
        mock_log,
    ):
        mock_post.return_value = provider_response(
            429,
            {
                "error": {
                    "message": "Requests are temporarily rate limited.",
                    "type": "requests",
                    "code": "rate_limit_exceeded",
                },
            },
            {"x-request-id": "req_rate_limit_123"},
        )

        result = ai_engine.generate_reply("student private message")

        self.assertEqual(429, result["code"])
        log_entry = json.loads(mock_log.call_args.args[0])
        self.assertEqual("openai_429", log_entry["event"])
        self.assertEqual(429, log_entry["http_status"])
        self.assertEqual("requests", log_entry["error_type"])
        self.assertEqual("rate_limit_exceeded", log_entry["error_code"])
        self.assertEqual(
            "Requests are temporarily rate limited.",
            log_entry["error_message"],
        )
        self.assertEqual("req_rate_limit_123", log_entry["request_id"])
        self.assertEqual(3, log_entry["attempt"])

    @patch("ai_engine.logger.error")
    @patch("ai_engine.requests.post")
    def test_insufficient_quota_429_logs_sanitized_diagnostics(
        self,
        mock_post,
        mock_log,
    ):
        mock_post.return_value = provider_response(
            429,
            {
                "error": {
                    "message": (
                        "Quota exceeded for student private message "
                        "with key test-openai-key."
                    ),
                    "type": "insufficient_quota",
                    "code": "insufficient_quota",
                },
            },
            {"request-id": "req_quota_456"},
        )

        result = ai_engine.generate_reply("student private message")

        self.assertEqual(429, result["code"])
        self.assertEqual(1, mock_post.call_count)
        log_entry = json.loads(mock_log.call_args.args[0])
        self.assertEqual(429, log_entry["http_status"])
        self.assertEqual("insufficient_quota", log_entry["error_type"])
        self.assertEqual("insufficient_quota", log_entry["error_code"])
        self.assertEqual(
            "Quota exceeded for [REDACTED] with key [REDACTED].",
            log_entry["error_message"],
        )
        self.assertEqual("req_quota_456", log_entry["request_id"])
        self.assertEqual(1, log_entry["attempt"])
        serialized = json.dumps(log_entry)
        self.assertNotIn("test-openai-key", serialized)
        self.assertNotIn("student private message", serialized)

    @patch("ai_engine.requests.post")
    def test_provider_429_is_bounded_and_returns_friendly_failure(self, mock_post):
        rate_limited = provider_response(
            429,
            {
                "error": {
                    "code": "rate_limit_exceeded",
                    "type": "requests",
                },
            },
            {"Retry-After": "0"},
        )
        mock_post.side_effect = [rate_limited, rate_limited, rate_limited]

        result = ai_engine.generate_reply("Hello")

        self.assertEqual(3, mock_post.call_count)
        self.assertEqual(429, result["code"])
        self.assertIn("temporarily rate-limited", result["message"])

    @patch("ai_engine.requests.post")
    def test_insufficient_quota_is_not_retried(self, mock_post):
        mock_post.return_value = provider_response(
            429,
            {
                "error": {
                    "code": "insufficient_quota",
                    "type": "insufficient_quota",
                },
            },
        )

        result = ai_engine.generate_reply("Hello")

        self.assertEqual(1, mock_post.call_count)
        self.assertEqual(429, result["code"])

    @patch("ai_engine.requests.post")
    def test_temporary_status_codes_retry_then_recover(self, mock_post):
        success = provider_response(
            200,
            {"choices": [{"message": {"content": "Recovered."}}]},
        )

        for status_code in (500, 502, 503):
            with self.subTest(status_code=status_code):
                failure = provider_response(
                    status_code,
                    {"error": {"message": "temporary provider failure"}},
                )
                mock_post.side_effect = [failure, success]
                result = ai_engine.generate_reply("Hello")
                self.assertEqual(
                    {"success": True, "reply": "Recovered."},
                    result,
                )
                self.assertEqual(2, mock_post.call_count)
                mock_post.reset_mock()

    @patch("ai_engine.requests.post")
    def test_invalid_api_keys_are_not_retried(self, mock_post):
        for status_code in (401, 403):
            with self.subTest(status_code=status_code):
                mock_post.return_value = provider_response(
                    status_code,
                    {"error": {"message": "invalid API key"}},
                )
                result = ai_engine.generate_reply("Hello")
                self.assertEqual(status_code, result["code"])
                self.assertIn("authentication failed", result["message"])
                self.assertEqual(1, mock_post.call_count)
                mock_post.reset_mock()

    @patch("ai_engine.requests.post")
    def test_timeout_is_retried_and_returns_safe_fallback(self, mock_post):
        mock_post.side_effect = [
            requests.Timeout("timed out"),
            requests.Timeout("timed out"),
            requests.Timeout("timed out"),
        ]

        result = ai_engine.generate_reply("Hello")

        self.assertEqual(3, mock_post.call_count)
        self.assertEqual(502, result["code"])
        self.assertIn("temporarily unavailable", result["message"])

    @patch("ai_engine.requests.post")
    def test_missing_api_key_does_not_call_provider(self, mock_post):
        with patch.object(ai_engine, "OPENAI_API_KEY", ""):
            result = ai_engine.generate_reply("Hello")

        self.assertFalse(result["success"])
        self.assertIn("OPENAI_API_KEY", result["message"])
        mock_post.assert_not_called()


if __name__ == "__main__":
    unittest.main()
