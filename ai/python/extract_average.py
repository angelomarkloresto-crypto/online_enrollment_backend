import os
import sys
import re
import json

# Disable oneDNN / PIR issue
os.environ["FLAGS_use_mkldnn"] = "0"
os.environ["FLAGS_enable_pir_api"] = "0"

from paddleocr import PaddleOCR


MIN_AVERAGE = 75
MAX_AVERAGE = 100


def normalize_text(text):
    text = text.lower()
    text = re.sub(r"\s+", " ", text)
    return text.strip()


def is_average_label(text):
    text = normalize_text(text)

    labels = [
        "general average for the semester",
        "grade average for the semester",
        "general average",
        "grade average",
        "average"
    ]

    return any(label in text for label in labels)


def extract_numbers(text):

    matches = re.findall(
        r"\b\d{1,3}(?:\.\d{1,2})?\b",
        text
    )

    numbers = []

    for value in matches:

        try:
            number = float(value)

            if MIN_AVERAGE <= number <= MAX_AVERAGE:
                numbers.append(number)

        except ValueError:
            pass

    return numbers


def get_center(box):

    x1, y1, x2, y2 = box

    return (
        (x1 + x2) / 2,
        (y1 + y2) / 2
    )


def distance(box1, box2):

    x1, y1 = get_center(box1)
    x2, y2 = get_center(box2)

    return ((x1 - x2) ** 2 + (y1 - y2) ** 2) ** 0.5


def get_result_data(result):

    data = result.json

    if callable(data):
        data = data()

    if isinstance(data, str):
        data = json.loads(data)

    res = data.get("res", data)

    return (
        res.get("rec_texts", []),
        res.get("rec_scores", []),
        res.get("rec_boxes", [])
    )


def main(image_path, grade_level):

    print("Loading PaddleOCR...")

    ocr = PaddleOCR(
        lang="en",
        device="cpu",
        enable_mkldnn=False,
        use_doc_orientation_classify=False,
        use_doc_unwarping=False,
        use_textline_orientation=False
    )

    print("Processing image...")
    print(image_path)
    print()

    results = ocr.predict(image_path)

    texts = []
    scores = []
    boxes = []

    for result in results:

        t, s, b = get_result_data(result)

        texts.extend(t)
        scores.extend(s)
        boxes.extend(b)


    # ========================================================
    # DEBUG: SHOW DETECTED TEXT
    # ========================================================

    print("=" * 70)
    print("DETECTED TEXT")
    print("=" * 70)

    for i, text in enumerate(texts):

        score = scores[i] if i < len(scores) else 0

        print(
            f"[{i}] {text} "
            f"(confidence={float(score):.3f})"
        )

    print()


    # ========================================================
    # SHS
    # ========================================================

    if grade_level >= 11:

        second_semester_index = None

        for i, text in enumerate(texts):

            if "second semester" in normalize_text(text):

                second_semester_index = i
                break


        if second_semester_index is None:

            print(json.dumps({
                "success": False,
                "message":
                    "Could not detect the Second Semester. "
                    "Please take a clearer photo of your report card."
            }, indent=4))

            return


        average_index = None

        for i in range(
            second_semester_index + 1,
            len(texts)
        ):

            if is_average_label(texts[i]):

                average_index = i
                break


        if average_index is None:

            print(json.dumps({
                "success": False,
                "message":
                    "Could not detect the General Average. "
                    "Please take a clearer photo of your report card."
            }, indent=4))

            return


        print(
            f"Second Semester label index: "
            f"{second_semester_index}"
        )

        print(
            f"Average label index: "
            f"{average_index}"
        )


        # ====================================================
        # FIND NEAREST VALID NUMBER
        # ====================================================

        candidates = []

        for i, text in enumerate(texts):

            if i == average_index:
                continue

            numbers = extract_numbers(text)

            if not numbers:
                continue

            if i >= len(boxes):
                continue

            number = numbers[0]

            d = distance(
                boxes[average_index],
                boxes[i]
            )

            confidence = float(
                scores[i]
            ) if i < len(scores) else 0


            candidates.append({
                "index": i,
                "text": text,
                "number": number,
                "distance": d,
                "confidence": confidence
            })


        if not candidates:

            print(json.dumps({
                "success": False,
                "message":
                    "Could not detect the average. "
                    "Please take a clearer photo of your report card."
            }, indent=4))

            return


        candidates.sort(
            key=lambda x: (
                x["distance"],
                -x["confidence"]
            )
        )


        best = candidates[0]


        print()
        print("=" * 70)
        print("BEST CANDIDATE")
        print("=" * 70)

        print(best)


        print()
        print("=" * 70)
        print("FINAL RESULT")
        print("=" * 70)

        print(json.dumps({
            "success": True,
            "level": "SHS",
            "semester": "Second Semester",
            "average": best["number"],
            "confidence": round(
                best["confidence"],
                3
            )
        }, indent=4))


    # ========================================================
    # JHS
    # ========================================================

    else:

        average_index = None

        for i, text in enumerate(texts):

            if is_average_label(text):

                average_index = i
                break


        if average_index is None:

            print(json.dumps({
                "success": False,
                "message":
                    "Could not detect the Grade Average. "
                    "Please take a clearer photo of your report card."
            }, indent=4))

            return


        candidates = []

        for i, text in enumerate(texts):

            if i == average_index:
                continue

            numbers = extract_numbers(text)

            if not numbers:
                continue

            if i >= len(boxes):
                continue

            number = numbers[0]

            d = distance(
                boxes[average_index],
                boxes[i]
            )

            confidence = float(
                scores[i]
            ) if i < len(scores) else 0


            candidates.append({
                "index": i,
                "text": text,
                "number": number,
                "distance": d,
                "confidence": confidence
            })


        if not candidates:

            print(json.dumps({
                "success": False,
                "message":
                    "Could not detect the average. "
                    "Please take a clearer photo of your report card."
            }, indent=4))

            return


        candidates.sort(
            key=lambda x: (
                x["distance"],
                -x["confidence"]
            )
        )

        best = candidates[0]


        print()
        print("=" * 70)
        print("FINAL RESULT")
        print("=" * 70)

        print(json.dumps({
            "success": True,
            "level": "JHS",
            "semester": None,
            "average": best["number"],
            "confidence": round(
                best["confidence"],
                3
            )
        }, indent=4))


# ============================================================
# START
# ============================================================

if len(sys.argv) < 3:

    print(
        'Usage: py -3.13 extract_average.py '
        '"image_path" grade_level'
    )

    sys.exit(1)


image_path = sys.argv[1]

try:
    grade_level = int(sys.argv[2])
except ValueError:

    print("Grade level must be a number.")
    sys.exit(1)


if not os.path.exists(image_path):

    print("Image not found:")
    print(image_path)
    sys.exit(1)


main(
    image_path,
    grade_level
)