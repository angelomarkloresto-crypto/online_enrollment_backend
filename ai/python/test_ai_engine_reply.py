import unittest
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


if __name__ == "__main__":
    unittest.main()
