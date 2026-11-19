import os

BASE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

PROMPT_FOLDER = os.path.join(BASE_DIR, "prompts")


def read_prompt(filename):

    path = os.path.join(PROMPT_FOLDER, filename)

    with open(path, "r", encoding="utf-8") as file:
        return file.read().strip()


def build_system_prompt():

    system_prompt = read_prompt("system_prompt.txt")

    enrollment = read_prompt("enrollment_rules.txt")

    education = read_prompt("educational_rules.txt")

    restricted = read_prompt("restricted_topics.txt")

    staff = read_prompt("staff_rules.txt")

    final_prompt = f"""
{system_prompt}

-------------------------------------

{enrollment}

-------------------------------------

{education}

-------------------------------------

{restricted}

-------------------------------------

{staff}

"""

    return final_prompt
