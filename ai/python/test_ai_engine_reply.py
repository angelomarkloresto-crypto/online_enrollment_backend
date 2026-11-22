import unittest
from unittest.mock import patch

import ai_engine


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


if __name__ == "__main__":
    unittest.main()
