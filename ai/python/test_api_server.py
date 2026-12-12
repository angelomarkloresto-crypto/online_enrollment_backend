import threading
import unittest
from unittest.mock import patch

import requests
from http.server import ThreadingHTTPServer

import api_server


class ApiServerTests(unittest.TestCase):
    def setUp(self):
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), api_server.Handler)
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()
        self.url = f"http://127.0.0.1:{self.server.server_port}/chat"

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=5)

    def post(self, message, token="test-service-token"):
        return requests.post(
            self.url,
            json={"message": message},
            headers={"Authorization": f"Bearer {token}"},
            timeout=5,
        )

    def test_multiple_consecutive_requests_have_no_application_rate_limit(self):
        with patch.object(api_server, "API_TOKEN", "test-service-token"), \
                patch.object(
                    api_server,
                    "generate_reply",
                    return_value={"success": True, "reply": "Hello."},
                ) as generate_reply:
            responses = [self.post(f"Message {index}") for index in range(3)]

        self.assertEqual([200, 200, 200], [response.status_code for response in responses])
        self.assertEqual(3, generate_reply.call_count)

    def test_message_length_limit_is_reasonable_and_preserves_authentication(self):
        with patch.object(api_server, "API_TOKEN", "test-service-token"), \
                patch.object(
                    api_server,
                    "generate_reply",
                    return_value={"success": True, "reply": "Hello."},
                ):
            accepted = self.post("x" * api_server.MAX_MESSAGE_LENGTH)
            rejected = self.post("x" * (api_server.MAX_MESSAGE_LENGTH + 1))
            unauthorized = self.post("Hello", token="wrong-token")

        self.assertEqual(200, accepted.status_code)
        self.assertEqual(400, rejected.status_code)
        self.assertEqual(401, unauthorized.status_code)

    def test_provider_429_is_forwarded_as_a_friendly_failure(self):
        with patch.object(api_server, "API_TOKEN", "test-service-token"), \
                patch.object(
                    api_server,
                    "generate_reply",
                    return_value={
                        "success": False,
                        "message": "Hirumi's AI provider is temporarily rate-limited.",
                        "code": 429,
                    },
                ):
            response = self.post("Hello")

        self.assertEqual(429, response.status_code)
        self.assertEqual(429, response.json()["code"])


if __name__ == "__main__":
    unittest.main()
