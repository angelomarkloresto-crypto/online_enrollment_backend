<?php
include __DIR__ . "/../../config/cors.php"; // handles CORS + Content-Type: application/json
include __DIR__ . "/../../config/db.php";
date_default_timezone_set("Asia/Manila");

/*
|--------------------------------------------------------------------------
| Hirumi Configuration
|--------------------------------------------------------------------------
| The Python AI service URL and service token are supplied to chat.php
| through PYTHON_AI_API_URL and PYTHON_AI_API_TOKEN. Provider credentials
| remain on the Python service.
*/

define("AI_NAME", "Hirumi");

define("AI_VERSION", "1.0");

// Shared with chat.php's message length guard, so both files agree on
// the limit instead of chat.php hardcoding its own copy of this number.
define("MAX_MESSAGE_LENGTH", 2000);
