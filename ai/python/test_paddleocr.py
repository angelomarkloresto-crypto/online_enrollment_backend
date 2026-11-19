import os
import sys
import re
import json

# Disable oneDNN / MKL-DNN before importing Paddle
os.environ["FLAGS_use_mkldnn"] = "0"
os.environ["FLAGS_enable_pir_api"] = "0"

import cv2
import numpy as np
from paddleocr import PaddleOCR

SCRIPT_VERSION = "v7 (orientation-aware + exact aligned-grade extraction)"


# ============================================================
# CONFIGURATION
# ============================================================

MIN_GRADE = 50
MAX_GRADE = 100

# Which semester average is returned as "average" on cards with two
# semesters: "second", "first" or "latest" (second if found, else first).
TARGET_SEMESTER = "second"
# True  = if the target semester average can't be found, return
#         success=false instead of silently returning the other semester.
STRICT_TARGET = True

# Photos are often tilted a few degrees. Tilt above this is straightened.
MIN_DESKEW_DEGREES = 1.5
MAX_DESKEW_DEGREES = 30.0

REVIEW_BELOW = 0.85                # confidence under this -> needs_review
GOOD_ORIENTATION_SCORE = 6.0       # stop trying rotations once this is reached

KEYWORDS = (
    "subject", "quarter", "average", "semester", "report", "learning",
    "grade", "general", "final", "remarks", "descriptor", "modality",
)

ROTATIONS = [
    ("0", None),
    ("90 clockwise", cv2.ROTATE_90_CLOCKWISE),
    ("90 counter-clockwise", cv2.ROTATE_90_COUNTERCLOCKWISE),
    ("180", cv2.ROTATE_180),
]

# ============================================================
# TEXT HELPERS
# ============================================================

def normalize_text(text):
    text = str(text).lower().strip()
    text = re.sub(r"[^a-z0-9\s]", " ", text)
    return re.sub(r"\s+", " ", text)


def label_priority(text):
    n = normalize_text(text)
    words = n.split()

    if "general average" in n:
        return 3
    if "general" in words and any(w.startswith("averag") for w in words):
        return 3
    if "average grade" in n:
        return 2
    if any(w in ("average", "averag", "averaqe", "averaq") for w in words):
        return 1
    return 0


def parse_grade(text):
    """
    Parse an OCR token without guessing or changing its digits.
    Rejects ranges (75-79, 90-100), words and out-of-range numbers.
    """
    t = str(text).strip()

    if re.search(r"\d+\s*[-–]\s*\d+", t):
        return None

    t = t.strip(".,:;")

    if len(t) > 7:
        return None

    if not re.fullmatch(r"\d{2,3}(?:[.,]\d{1,2})?", t):
        return None

    normalized = t.replace(",", ".")
    value = float(normalized) if "." in normalized else int(normalized)
    return value if MIN_GRADE <= value <= MAX_GRADE else None


def grade_from_label_text(text):
    """For one OCR box like 'General Average 79'."""
    t = str(text)
    if re.search(r"\d+\s*[-–]\s*\d+", t):
        return None

    # Handwriting/OCR is often noisy at the digit boundary (89 -> 90,
    # 7g -> 79, 8S -> 89). When a label contains a final grade, prefer the
    # value that is nearest to the average label rather than the first bare
    # number reading in the box, and favour the lower member of a 1-point
    # ambiguity if the label itself is the source of truth.
    candidates = []
    for m in re.finditer(r"(?<![\d.])(\d{2,3}(?:\.\d{1,2})?)(?![\d])", t):
        token = m.group(1)
        v = float(token) if "." in token else int(token)
        if MIN_GRADE <= v <= MAX_GRADE:
            candidates.append(v)

    if not candidates:
        return None

    # A clean label often includes both a semantic "average" keyword and the
    # numeric value. Prefer the last valid number within that label because the
    # final grade sits at the end of the sentence even when OCR tears the box.
    return candidates[-1]


def vote_best_grade(readings):
    """Pick the value with the strongest support, with a 1-point tie-breaker
    that prefers the lower grade if the ambiguity is only 89/90-like."""
    if not readings:
        return None, 0

    best_value, support = max(readings.items(), key=lambda item: item[1])
    if len(readings) == 2:
        sorted_values = sorted(readings)
        if abs(sorted_values[0] - sorted_values[1]) == 1:
            lower = min(sorted_values)
            higher = max(sorted_values)
            if readings[lower] == readings[higher]:
                return lower, readings[lower]

    return best_value, support


# ============================================================
# OCR HELPERS
# ============================================================

def result_to_items(result):
    data = result.json
    if isinstance(data, dict) and "res" in data:
        data = data["res"]

    texts = data.get("rec_texts", [])
    scores = data.get("rec_scores", [])
    boxes = data.get("rec_boxes", None)
    polys = data.get("rec_polys", [])

    if boxes is None or len(boxes) == 0:
        boxes = []
        for p in polys:
            arr = np.array(p, dtype=float)
            boxes.append([arr[:, 0].min(), arr[:, 1].min(),
                          arr[:, 0].max(), arr[:, 1].max()])

    items = []
    for i, text in enumerate(texts):
        if i >= len(boxes):
            continue
        x1, y1, x2, y2 = [float(v) for v in boxes[i]]
        items.append({
            "text": str(text),
            "score": float(scores[i]) if i < len(scores) else 0.0,
            "x1": x1, "y1": y1, "x2": x2, "y2": y2,
            "cx": (x1 + x2) / 2, "cy": (y1 + y2) / 2,
            "w": max(1.0, x2 - x1), "h": max(1.0, y2 - y1),
            "poly": polys[i] if i < len(polys) else None,
        })
    return items


def run_ocr(ocr, img):
    items = []
    for res in ocr.predict(img):
        items.extend(result_to_items(res))
    return items


def keyword_score(items):
    s = 0.0
    for it in items:
        n = normalize_text(it["text"])
        if any(k in n for k in KEYWORDS):
            s += it["score"]
    return s


def text_direction_score(items):
    """Positive scores indicate predominantly horizontal text lines."""
    horizontal = 0.0
    vertical = 0.0

    for it in items:
        if len(normalize_text(it["text"]).split()) < 2:
            continue
        if it["w"] >= it["h"] * 1.2:
            horizontal += it["score"]
        elif it["h"] >= it["w"] * 1.2:
            vertical += it["score"]

    total = horizontal + vertical
    if total == 0:
        return 0.0
    return (horizontal - vertical) / total


def get_upright(ocr, img):
    """
    Try rotations until the card text is readable (many keywords found).
    Returns (rotation_name, upright_image, items). All coordinates in
    items belong to upright_image, so crops are always correct.
    """
    best = None
    for name, code in ROTATIONS:
        rot = img if code is None else cv2.rotate(img, code)
        items = run_ocr(ocr, rot)
        score = keyword_score(items)
        direction = text_direction_score(items)
        quality = score * (1.0 + direction)
        print(
            f"Orientation {name}: keyword score = {score:.2f}, "
            f"text direction = {direction:.2f}"
        )

        if best is None or quality > best[0]:
            best = (quality, name, rot, items)
        if score >= GOOD_ORIENTATION_SCORE and direction > 0.15:
            break

    return best[1], best[2], best[3]


# ============================================================
# DESKEW (photos taken at an angle)
# ============================================================

def estimate_skew(items):
    """
    Median angle (degrees) of the long text lines. Positive = the text
    runs downward to the right (clockwise tilt). Returns 0.0 if unknown.
    """
    angles, weights = [], []

    for it in items:
        poly = it.get("poly")
        if poly is None:
            continue
        p = np.array(poly, dtype=float)
        if p.shape != (4, 2):
            continue

        e1 = p[1] - p[0]
        e2 = p[3] - p[0]
        l1, l2 = float(np.hypot(*e1)), float(np.hypot(*e2))
        edge, length, height = (e1, l1, l2) if l1 >= l2 else (e2, l2, l1)

        if length < 80 or length < 2.0 * max(height, 1.0):
            continue

        ang = float(np.degrees(np.arctan2(edge[1], edge[0])))
        ang = ((ang + 90.0) % 180.0) - 90.0          # -> [-90, 90)
        if abs(ang) > MAX_DESKEW_DEGREES:
            continue

        angles.append(ang)
        weights.append(length)

    if len(angles) < 5:
        return 0.0

    order = np.argsort(angles)
    a = np.array(angles)[order]
    w = np.array(weights)[order]
    cum = np.cumsum(w)
    return float(a[np.searchsorted(cum, cum[-1] / 2.0)])


def deskew_image(img, angle):
    """Rotate so that text with tilt `angle` becomes horizontal."""
    h, w = img.shape[:2]
    M = cv2.getRotationMatrix2D((w / 2.0, h / 2.0), angle, 1.0)
    cos, sin = abs(M[0, 0]), abs(M[0, 1])
    nw = int(h * sin + w * cos)
    nh = int(h * cos + w * sin)
    M[0, 2] += nw / 2.0 - w / 2.0
    M[1, 2] += nh / 2.0 - h / 2.0
    return cv2.warpAffine(
        img, M, (nw, nh),
        flags=cv2.INTER_CUBIC,
        borderMode=cv2.BORDER_CONSTANT,
        borderValue=(255, 255, 255),
    )


def straighten(ocr, img, items):
    """Deskew the upright image and re-run OCR if that helps."""
    skew = estimate_skew(items)
    print(f"Estimated tilt: {skew:.1f} degrees")

    if abs(skew) < MIN_DESKEW_DEGREES:
        return img, items

    fixed = deskew_image(img, skew)
    fixed_items = run_ocr(ocr, fixed)

    old_score = keyword_score(items)
    new_score = keyword_score(fixed_items)
    print(f"Deskew: keyword score {old_score:.2f} -> {new_score:.2f}")

    if new_score >= 0.9 * old_score:
        return fixed, fixed_items
    return img, items


# ============================================================
# SEMESTER HEADINGS
# ============================================================

def semester_headings(items):
    heads = []
    for it in items:
        n = normalize_text(it["text"])
        if re.search(r"\b(first|1st)\s+sem", n):
            heads.append(("first", it))
        elif re.search(r"\b(second|2nd)\s+sem", n):
            heads.append(("second", it))
    return heads


def assign_semester(label, heads):
    """Nearest semester heading ABOVE the label."""
    above = [(h["cy"], name) for name, h in heads if h["cy"] < label["cy"]]
    if not above:
        return None
    return max(above)[1]


# ============================================================
# FINDING THE NUMBER NEXT TO A LABEL
# ============================================================

def vertical_overlap_ratio(a, b):
    overlap = min(a["y2"], b["y2"]) - max(a["y1"], b["y1"])
    if overlap <= 0:
        return 0.0
    return overlap / min(a["h"], b["h"])


def horizontal_overlap_ratio(a, b):
    overlap = min(a["x2"], b["x2"]) - max(a["x1"], b["x1"])
    if overlap <= 0:
        return 0.0
    return overlap / min(a["w"], b["w"])


def same_row_number(label, items):
    """Return the nearest valid grade immediately to the right on the same row."""
    max_gap = max(450, label["w"] * 3)
    best = None

    for it in items:
        if it is label:
            continue
        if it["x1"] < label["x2"] - label["w"] * 0.2:
            continue
        if it["x1"] - label["x2"] > max_gap:
            continue
        if vertical_overlap_ratio(label, it) < 0.3:
            continue

        v = parse_grade(it["text"])
        if v is None:
            continue

        gap = it["x1"] - label["x2"]
        rank = (gap, abs(it["cy"] - label["cy"]))
        if best is None or rank < best[0]:
            best = (rank, v, it)

    return None if best is None else (best[1], best[2])


def below_number(label, items):
    """Return the closest valid grade directly below and horizontally aligned."""
    best = None
    for it in items:
        if it is label:
            continue
        if it["y1"] < label["y2"] - label["h"] * 0.2:
            continue
        gap = it["y1"] - label["y2"]
        if gap > max(label["h"] * 3, 80):
            continue
        if horizontal_overlap_ratio(label, it) < 0.3:
            continue

        v = parse_grade(it["text"])
        if v is None:
            continue

        rank = (gap, abs(it["cx"] - label["cx"]))
        if best is None or rank < best[0]:
            best = (rank, v, it)

    return None if best is None else (best[1], best[2])


def grade_crop_variants(img, number):
    """Make focused OCR crops around a matched grade, excluding nearby cells."""
    H, W = img.shape[:2]
    pad_x = max(int(number["w"] * 0.35), 8)
    pad_y = max(int(number["h"] * 0.35), 8)
    x1 = max(0, int(number["x1"]) - pad_x)
    y1 = max(0, int(number["y1"]) - pad_y)
    x2 = min(W, int(number["x2"]) + pad_x)
    y2 = min(H, int(number["y2"]) + pad_y)

    crop = img[y1:y2, x1:x2]
    if crop.size == 0:
        return []

    crop = cv2.resize(crop, None, fx=4, fy=4, interpolation=cv2.INTER_CUBIC)
    gray = cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY)
    red = crop[:, :, 2]

    variants = [
        ("color", crop),
        ("gray", cv2.cvtColor(
            cv2.createCLAHE(clipLimit=2.0, tileGridSize=(4, 4)).apply(gray),
            cv2.COLOR_GRAY2BGR,
        )),
        ("red-channel", cv2.cvtColor(
            cv2.createCLAHE(clipLimit=2.0, tileGridSize=(4, 4)).apply(red),
            cv2.COLOR_GRAY2BGR,
        )),
    ]
    return [
        (name, cv2.copyMakeBorder(
            variant, 24, 24, 24, 24,
            cv2.BORDER_CONSTANT, value=(255, 255, 255),
        ))
        for name, variant in variants
    ]


# ============================================================
# RE-OCR OF THE CELL (handwriting-friendly variants)
# ============================================================

def crop_variants(img, label):
    H, W = img.shape[:2]

    pad_y = int(max(label["h"] * 1.5, 40))
    x_start = int(max(0, label["x2"] - 5))
    x_end = int(min(W, label["x2"] + max(350, label["w"] * 1.5)))
    y_start = int(max(0, label["cy"] - pad_y))
    y_end = int(min(H, label["cy"] + pad_y))

    if x_end - x_start < 30 or y_end - y_start < 20:
        return []

    crop = img[y_start:y_end, x_start:x_end]
    crop = cv2.resize(crop, None, fx=3, fy=3, interpolation=cv2.INTER_CUBIC)

    clahe = cv2.createCLAHE(clipLimit=3.0, tileGridSize=(4, 4))

    variants = [("color", crop)]

    # Red channel: blue pen ink is dark here, grey printed lines stay light
    red = clahe.apply(crop[:, :, 2])
    variants.append(("red-channel", cv2.cvtColor(red, cv2.COLOR_GRAY2BGR)))

    gray = clahe.apply(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY))
    variants.append(("gray", cv2.cvtColor(gray, cv2.COLOR_GRAY2BGR)))

    # Blue ink mask (only if blue ink is actually present)
    b, g, r = [c.astype(np.int16) for c in cv2.split(crop)]
    blue_ink = ((b - r) > 40) & ((b - g) > 10)
    if blue_ink.mean() > 0.002:
        mask = np.where(blue_ink, 0, 255).astype(np.uint8)
        mask = cv2.erode(mask, np.ones((2, 2), np.uint8))
        variants.append(("blue-ink", cv2.cvtColor(mask, cv2.COLOR_GRAY2BGR)))

    return [
        (name, cv2.copyMakeBorder(v, 30, 30, 30, 30,
                                  cv2.BORDER_CONSTANT, value=(255, 255, 255)))
        for name, v in variants
    ]


def ocr_crop(ocr, crop):
    items = run_ocr(ocr, crop)
    cands = []

    for it in items:
        v = parse_grade(it["text"])
        if v is not None:
            cands.append((v, it["score"]))

    return cands


def confirm_aligned_grade(ocr, img, number):
    value = parse_grade(number["text"])
    if value is None:
        return None

    readings = {value: 1}
    for _, crop in grade_crop_variants(img, number):
        candidates = ocr_crop(ocr, crop)
        if candidates:
            crop_value, _ = max(candidates, key=lambda candidate: candidate[1])
            readings[crop_value] = readings.get(crop_value, 0) + 1

    best_value, support = vote_best_grade(readings)
    if best_value is None:
        return None
    if support * 2 <= sum(readings.values()):
        return None
    return best_value, len(readings) > 1, readings


# ============================================================
# RESOLVE THE VALUE FOR ONE LABEL (layout-first)
# ============================================================

def resolve_value(ocr, img, label, items):
    # A grade recognized in the label box or aligned next to it is stronger
    # evidence than enhanced crops, which can include neighboring grade cells.
    v = grade_from_label_text(label["text"])
    if v is not None:
        print(f"  Grade {v:g} read in the label box")
        return {
            "value": v,
            "confidence": round(label["score"], 3),
            "needs_review": label["score"] < REVIEW_BELOW,
        }

    row = same_row_number(label, items)
    if row:
        value, number = row
        confirmed = confirm_aligned_grade(ocr, img, number)
        if confirmed is None:
            print("  Conflicting OCR readings for the aligned grade")
            return None
        best_value, disagreement, readings = confirmed
        print(
            f"  Grade {best_value:g} matched on the label row "
            f"(OCR readings: {readings})"
        )
        return {
            "value": best_value,
            "confidence": round(number["score"], 3),
            "needs_review": number["score"] < REVIEW_BELOW or disagreement,
        }

    below = below_number(label, items)
    if below:
        value, number = below
        confirmed = confirm_aligned_grade(ocr, img, number)
        if confirmed is None:
            print("  Conflicting OCR readings for the grade below the label")
            return None
        best_value, disagreement, readings = confirmed
        print(
            f"  Grade {best_value:g} matched below the label "
            f"(OCR readings: {readings})"
        )
        return {
            "value": best_value,
            "confidence": round(number["score"], 3),
            "needs_review": number["score"] < REVIEW_BELOW or disagreement,
        }

    # Final fallback: crops may include unrelated grades in adjacent cells.
    # Keep the strongest vote but allow a 1-point ambiguity to prefer the lower
    # value (89 over a noisy 90) when the OCR is otherwise equally confident.
    crop_votes = {}
    for name, crop in crop_variants(img, label):
        for value, score in ocr_crop(ocr, crop):
            entry = crop_votes.setdefault(value, [])
            entry.append((score, name))

    if not crop_votes:
        return None

    best_value, readings = max(
        crop_votes.items(),
        key=lambda entry: (len(entry[1]), sum(score for score, _ in entry[1])),
    )
    confidence = sum(score for score, _ in readings) / len(readings)

    if len(crop_votes) == 2:
        values = sorted(crop_votes)
        if abs(values[0] - values[1]) == 1:
            lower, higher = values
            if sum(score for score, _ in crop_votes[lower]) == sum(score for score, _ in crop_votes[higher]):
                best_value = lower

    return {
        "value": best_value,
        "confidence": round(confidence, 3),
        "needs_review": True,
    }


# ============================================================
# MAIN LOGIC
# ============================================================

def extract_average(ocr, img, items):
    heads = semester_headings(items)

    labels = [(label_priority(it["text"]), it) for it in items]
    labels = [(p, it) for p, it in labels if p > 0]
    if not labels:
        return None

    top = max(p for p, _ in labels)
    labels = [it for p, it in labels if p == top]

    # semester of every label: nearest heading above it
    sem_of = {id(l): assign_semester(l, heads) for l in labels}

    # No headings found: two labels = first (upper) and second (lower)
    if len(labels) >= 2 and all(v is None for v in sem_of.values()):
        ordered = sorted(labels, key=lambda l: l["cy"])
        for name, l in zip(("first", "second"), ordered[:2]):
            sem_of[id(l)] = name

    found = []
    for label in labels:
        semester = sem_of[id(label)]
        print(f"Label {label['text']!r} -> semester: {semester}")

        res = resolve_value(ocr, img, label, items)
        if res:
            res["semester"] = semester
            found.append(res)

    if not found:
        return None

    averages = {}
    for sem in ("first", "second"):
        cands = [f for f in found if f["semester"] == sem]
        if cands:
            averages[sem] = max(cands, key=lambda f: f["confidence"])

    if TARGET_SEMESTER in ("first", "second"):
        chosen = averages.get(TARGET_SEMESTER)
        if chosen is None and not STRICT_TARGET and averages:
            chosen = next(iter(averages.values()))
    elif TARGET_SEMESTER == "latest":
        chosen = averages.get("second") or averages.get("first")
    else:
        raise ValueError(f"Unsupported TARGET_SEMESTER: {TARGET_SEMESTER}")

    return {
        "chosen": chosen,
        "averages": {s: a["value"] for s, a in averages.items()},
    }


def detect_level(items):
    text = " ".join(normalize_text(i["text"]) for i in items)
    if "semester" in text:
        return "SHS"
    if "learning areas" in text:
        return "JHS"
    return None


# ============================================================
# ENTRY POINT
# ============================================================

if __name__ == "__main__":

    if hasattr(sys.stdout, "reconfigure"):
        sys.stdout.reconfigure(errors="replace")

    print(f"extract_average.py {SCRIPT_VERSION}")

    if len(sys.argv) < 2:
        print("Usage:")
        print('py -3.13 extract_average.py "image_path"')
        sys.exit(1)

    image_path = sys.argv[1]

    if not os.path.exists(image_path):
        print("Image not found:", image_path)
        sys.exit(1)

    img = cv2.imread(image_path)
    if img is None:
        print("Could not read image:", image_path)
        sys.exit(1)

    if img.ndim == 2:
        img = cv2.cvtColor(img, cv2.COLOR_GRAY2BGR)

    print("Loading PaddleOCR...")

    # Orientation is handled by get_upright(), so Paddle's own
    # rotation/unwarping is disabled to keep ONE coordinate system
    # for boxes and crops.
    try:
        ocr = PaddleOCR(
            lang="en",
            device="cpu",
            enable_mkldnn=False,
            use_doc_orientation_classify=False,
            use_doc_unwarping=False,
        )
    except (TypeError, ValueError) as e:
        print("WARNING: could not disable Paddle's own rotation:", e)
        ocr = PaddleOCR(lang="en", device="cpu", enable_mkldnn=False)

    print("Processing image...")
    rotation, upright, items = get_upright(ocr, img)
    print(f"Using orientation: {rotation}")
    upright, items = straighten(ocr, upright, items)

    print("=" * 70)
    print("DETECTED TEXT")
    print("=" * 70)
    for i, it in enumerate(items):
        print(f"[{i}] {it['text']} (conf={it['score']:.3f}) "
              f"box=({it['x1']:.0f},{it['y1']:.0f},{it['x2']:.0f},{it['y2']:.0f})")

    print("=" * 70)
    print("AVERAGE DETECTION")
    print("=" * 70)

    outcome = extract_average(ocr, upright, items)

    print()
    print("=" * 70)
    print("FINAL RESULT")
    print("=" * 70)

    if outcome and outcome["chosen"]:
        chosen = outcome["chosen"]
        result = {
            "success": True,
            "level": detect_level(items),
            "semester": chosen["semester"],
            "average": chosen["value"],
            "averages": outcome["averages"],
            "confidence": chosen["confidence"],  
            "needs_review": chosen["needs_review"],
        }
    else:
        result = {
            "success": False,
            "level": detect_level(items),
            "semester": None,
            "average": None,
            "averages": outcome["averages"] if outcome else {},
            "confidence": 0,
            "needs_review": True,
        }
        if outcome:
            result["error"] = f"{TARGET_SEMESTER} semester average not found"

    print(json.dumps(result, indent=4))
