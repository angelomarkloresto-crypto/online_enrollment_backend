import json
import os
import re

"""
conversation_memory.py
-----------------------------------------------------------------
Lightweight, file-based conversation memory for Hirumi.

Without this, ai_engine.py treats every message as a brand-new
conversation — Hirumi has no idea what was said one message ago.
This module stores a short rolling history per user (keyed by
student_id, which is also used for admins) so multi-turn context
works, e.g.:

  Admin: "What are the Grade 7 requirements?"
  Hirumi: [lists them]
  Admin: "What about Grade 8?"          <- needs to know "what about"
                                            refers to requirements

LIMITATIONS (by design, not accidental):
- Requires a stable id (student_id / admin id) passed in from
  chat.php. If none is provided (guest/anonymous), memory is
  skipped entirely rather than guessing — mixing two different
  anonymous users' history together would be worse than no memory.
- History is capped (default: last 12 messages = 6 exchanges) to
  keep token usage predictable on the free-tier model's limits.
- This is local file storage, fine for a capstone demo. For real
  concurrent production use, this should move to the same database
  config.php already connects to (db.php), not flat files.
"""

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
MEMORY_DIR = os.path.join(BASE_DIR, "conversations")

DEFAULT_MAX_MESSAGES = 12  # 6 user+assistant exchanges


def _ensure_memory_dir():
    os.makedirs(MEMORY_DIR, exist_ok=True)


def _sanitize_id(raw_id: str) -> str:
    """
    Turns an arbitrary student/admin id into a safe filename.
    Prevents path traversal (e.g. "../../etc/passwd") and strips
    anything that isn't alphanumeric, dash, or underscore.
    """
    if not raw_id:
        return ""
    safe = re.sub(r"[^A-Za-z0-9_-]", "", str(raw_id))
    return safe[:100]  # also cap length, just in case


def _path_for(session_id: str) -> str:
    return os.path.join(MEMORY_DIR, f"{session_id}.json")


def load_history(raw_id: str, max_messages: int = DEFAULT_MAX_MESSAGES):
    """
    Returns a list of {"role": "user"|"assistant", "content": "..."}
    for this id, oldest first. Returns [] if no id, no file, or the
    file is unreadable/corrupted (fails safe — never crashes the
    caller over a memory read).
    """
    session_id = _sanitize_id(raw_id)
    if not session_id:
        return []

    path = _path_for(session_id)
    if not os.path.exists(path):
        return []

    try:
        with open(path, "r", encoding="utf-8") as f:
            history = json.load(f)
        if not isinstance(history, list):
            return []
        return history[-max_messages:]
    except Exception:
        return []


def save_turn(raw_id: str, user_message: str, assistant_reply: str,
              max_messages: int = DEFAULT_MAX_MESSAGES):
    """
    Appends this user/assistant exchange to the stored history and
    trims it to max_messages. No-op if raw_id is empty (guest chats
    aren't persisted). Fails silently on write errors so a memory
    problem never breaks the actual chat response.
    """
    session_id = _sanitize_id(raw_id)
    if not session_id:
        return

    _ensure_memory_dir()
    history = load_history(session_id, max_messages=max_messages * 10)  # load generously before trimming

    history.append({"role": "user", "content": user_message})
    history.append({"role": "assistant", "content": assistant_reply})
    history = history[-max_messages:]

    try:
        with open(_path_for(session_id), "w", encoding="utf-8") as f:
            json.dump(history, f, ensure_ascii=False, indent=2)
    except Exception:
        pass  # non-fatal: memory just won't persist this turn


def clear_history(raw_id: str) -> bool:
    """Deletes stored history for this id. Returns True if a file was removed."""
    session_id = _sanitize_id(raw_id)
    if not session_id:
        return False

    path = _path_for(session_id)
    if os.path.exists(path):
        try:
            os.remove(path)
            return True
        except Exception:
            return False
    return False
