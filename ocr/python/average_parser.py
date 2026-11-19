import re
import cv2
import pytesseract
from helper import extract_grades, compute_average


# Same column boundary logic as crop_to_grades_table in image_preprocessing.py:
# after that crop, the grades table's rightmost "Semester Final Grade" column
# sits roughly in this horizontal band. A bit of margin on both sides is
# intentional — it's cheap (digit-only OCR ignores anything that isn't
# 60-100) and tolerates slightly different photo framing better than a
# pixel-tight crop would.
#
# FIXED: 0.60-0.88 was verified against a real photographed card to land
# squarely on the "Quarter 1/2" and "Quarter 3/4" columns instead — the
# actual "Semester Final Grade" column (where the General Average row's
# number lives) sits further right and was being cut off entirely, so
# this scan silently found nothing on real-world photos. Widened right up
# to near the table's right edge so the Final Grade column is reliably
# included; left edge moved right to matching so the wider band doesn't
# start pulling in Quarter-column numbers too (a row can have BOTH a
# quarter grade and a final grade in range, and only the final grade
# column should feed this scan).
GRADE_COLUMN_LEFT_FRACTION  = 0.78
GRADE_COLUMN_RIGHT_FRACTION = 0.99


def find_average_from_column(image):
    """
    Locates the general average WITHOUT needing to read the "General
    Average" label text at all.

    Why: on a real scanned report card, that label can be smudged/shadowed
    (a physical mark on the paper, a shadow from the phone taking the
    photo, etc.) even when the actual number next to it is perfectly
    legible. When that happens, text-based regex matching on
    "General Average..." has nothing to match against for that row.

    This works around it structurally: the "General Average for the
    Semester" row is always the LAST row of its section (after all the
    individual subject grades, before the next section starts). So if we
    isolate just the rightmost grade column and OCR it in digit-only mode,
    top to bottom, the LAST valid number (60-100) we find IS the general
    average for that section — for a 2-semester SHS card, that's the last
    number overall = 2nd semester average. For a 1-semester JHS card, it's
    just the one true average. No label text needs to be readable at all.

    Returns None if no valid number was found (caller falls back to the
    text-based method).
    """
    try:
        height, width = image.shape[:2]
        left  = int(width * GRADE_COLUMN_LEFT_FRACTION)
        right = int(width * GRADE_COLUMN_RIGHT_FRACTION)
        column = image[:, left:right]

        text = pytesseract.image_to_string(
            column,
            lang="eng",
            config="--oem 3 --psm 6 -c tessedit_char_whitelist=0123456789"
        )

        numbers = re.findall(r'\b([6-9][0-9]|100)\b', text)
        values = [int(n) for n in numbers if 60 <= int(n) <= 100]

        return values[-1] if values else None
    except Exception:
        return None


def find_general_average(text):
    """
    Find General Average from OCR text.

    KEY FIX for SHS report cards:
    SHS cards have TWO semester tables, each with their own
    "General Average for the Semester". We find ALL matches
    and return the LAST one — which is the 2nd semester average.

    For JHS cards with only one table, there's only one match,
    so returning the last = returning the only one.
    """

    # Most specific pattern first — exact phrase on SHS report cards
    # "General Average for the Semester | 89"
    specific_patterns = [
        # Tolerant patterns FIRST: real OCR output often has a short run of
        # misrecognized noise characters right at the label/value boundary
        # (e.g. "...the Semester age 89%" — "age" is OCR noise, not real
        # text). [^\d]{0,15} allows up to 15 non-digit characters between
        # the label and the number instead of requiring exact adjacency,
        # which was silently failing to match on real report card scans.
        r'General\s+Average\s+for\s+the\s+Semester[^\d]{0,15}(\d{2,3})',
        r'GENERAL\s+AVERAGE\s+FOR\s+THE\s+SEMESTER[^\d]{0,15}(\d{2,3})',
        # Strict patterns as secondary — cleaner match when OCR is clean
        r'General\s+Average\s+for\s+the\s+Semester\s*[\|\:\-\s]+\s*(\d{2,3})',
        r'GENERAL\s+AVERAGE\s+FOR\s+THE\s+SEMESTER\s*[\|\:\-\s]+\s*(\d{2,3})',
        r'General\s+Average\s+for\s+the\s+Semester\s+(\d{2,3})',
        r'GENERAL\s+AVERAGE\s+FOR\s+THE\s+SEMESTER\s+(\d{2,3})',
    ]

    # Fallback patterns — less specific, used if above fail
    fallback_patterns = [
        r'General\s*Average[^\d]{0,15}(\d{2,3})',
        r'GENERAL\s*AVERAGE[^\d]{0,15}(\d{2,3})',
        r'General\s*Average\s*[\|\:\-\s]+\s*(\d{2,3})',
        r'GENERAL\s*AVERAGE\s*[\|\:\-\s]+\s*(\d{2,3})',
        r'GENERAL\s*AVERAGE[:\s]*(\d{2,3})',
        r'AVERAGE[:\s]*(\d{2,3})',
        r'FINAL\s*RATING[:\s]*(\d{2,3})',
        r'FINAL\s*AVERAGE[:\s]*(\d{2,3})',
    ]

    # Collect (position, value) across EVERY tier/pattern together, then
    # pick the value at the HIGHEST position — i.e. whatever physically
    # occurs LAST in the document, regardless of which tier/pattern found
    # it. For an SHS card this is what makes "last occurrence in the
    # text" reliably equal "2nd semester's General Average".
    #
    # BUG THIS FIXES: the previous version tried tiers in sequence and
    # returned as soon as the FIRST tier produced any match at all
    # ("last_number_after_label" ran first and returned early). That tier
    # also cut its search window at the first bare newline. Real SHS scans
    # frequently OCR the label and its number onto separate lines within
    # the same table row — and that line-wrap doesn't happen the same way
    # for both semesters' rows. So it was common for only the 1st
    # semester's occurrence to survive the newline cut, that tier would
    # return early with just that one candidate, and the function would
    # hand back the 1st semester average — never even trying the other,
    # more newline-tolerant patterns that would have caught the 2nd
    # semester's row. Merging every tier into one pool before picking the
    # last position fixes that: whichever match is furthest into the
    # text wins, no matter which tier/pattern found it or which line it
    # wrapped onto.
    def last_number_after_label(label_pattern, window_chars=60):
        candidates = []
        for m in re.finditer(label_pattern, text, re.IGNORECASE):
            window = text[m.end():m.end() + window_chars]
            # Stop the window at the next "General"/"Average" label so we
            # don't accidentally pull in a number from an unrelated
            # section further down. Deliberately do NOT stop at a plain
            # newline — the label and its value are frequently OCR'd onto
            # separate lines within the same table row, and cutting there
            # was the root cause of dropping valid 2nd-semester matches.
            window = re.split(r'General|Average', window, maxsplit=1, flags=re.IGNORECASE)[0]
            nums = re.findall(r'(\d{2,3})', window)
            valid = [int(n) for n in nums if 60 <= int(n) <= 100]
            if valid:
                candidates.append((m.start(), valid[-1]))
        return candidates

    def pattern_matches(patterns):
        candidates = []
        for pattern in patterns:
            for m in re.finditer(pattern, text, re.IGNORECASE):
                value = int(m.group(1))
                if 60 <= value <= 100:
                    candidates.append((m.start(), value))
        return candidates

    candidates = last_number_after_label(r'General\s+Average\s+for\s+the\s+Semester')
    candidates += pattern_matches(specific_patterns)

    # Fallback (looser "AVERAGE:" / "FINAL RATING:" style) patterns only
    # get added to the pool when the more specific, label-anchored tiers
    # above found nothing at all — they're a last resort, not something
    # that should be allowed to outrank a genuine "General Average for
    # the Semester" match just because it happens to sit later in the
    # OCR text (e.g. an unrelated "AVERAGE:" line elsewhere on the page).
    if not candidates:
        candidates = pattern_matches(fallback_patterns)

    if not candidates:
        return None

    candidates.sort(key=lambda c: c[0])
    return candidates[-1][1]


def extract_semester_grades(text):
    """
    For SHS cards: try to extract only 2nd semester grades
    by splitting the text at the 2nd semester section.

    Looks for "Second Semester" heading to split the text,
    then extracts grades only from that section.
    """
    # Try to find "Second Semester" section
    split_patterns = [
        r'Second\s+Semester',
        r'SECOND\s+SEMESTER',
        r'2nd\s+Semester',
        r'2ND\s+SEMESTER',
    ]

    for pattern in split_patterns:
        parts = re.split(pattern, text, flags=re.IGNORECASE, maxsplit=1)
        if len(parts) == 2:
            # Return grades from the 2nd semester section only
            return extract_grades(parts[1])

    # No "Second Semester" found — return all grades (JHS case)
    return extract_grades(text)


def parse_average(text, image=None):
    """
    Main entry point.
    Returns the detected general average.

    Priority (REVISED after testing against a real photographed SHS card
    where the label and its number OCR'd into disconnected text blocks —
    common when there's a wide gutter between the "General Average for
    the Semester" label cell and the Final Grade number cell):
    1. Text-based "General Average for the Semester" regex matching.
       Most trustworthy when the label AND its number both OCR'd
       legibly and adjacent to each other, since it's semantically
       anchored to the actual label.
    2. Column-based scan of the grade column. Purpose-built for exactly
       the case where step 1 finds nothing — it reads only the
       "Semester Final Grade" column top-to-bottom and needs no label
       text at all, so it isn't affected by the label/number being torn
       apart during OCR. Verified against a real card to return the
       correct value in exactly this situation.
    3. Grade-averaging fallback (mean of individual subject grades in
       the relevant semester section) — LAST resort, not before the
       column scan. This was previously tried before the column scan,
       on the reasoning that it "empirically outperformed" it — but
       that earlier testing was against a column scan that had a real
       bug (its fixed-fraction crop was landing on the Quarter columns
       instead of the Final Grade column, so it always failed and never
       got a fair comparison). With that fixed, this averaging fallback
       is what it always should have been: a rough approximation, not
       the true reported average — it mixes in every quarter grade
       alongside final grades from the semester section, so it can land
       close to the real number without actually being it. Kept only as
       a fallback for when the column scan also can't find anything.

    IMPORTANT CAVEAT (confirmed via testing against a real report card):
    no combination of cropping/regex/column-scanning can correctly read
    a number whose pixels are physically obscured on the source photo
    (ink mark, shadow, crease, etc.). This function will do its best
    and return its best guess, but the frontend's editable OCR-result
    field (so the student can review/correct before submitting) is the
    real safety net for that case — not something to try to eliminate
    entirely in this file.
    """

    # Step 1: Direct average detection from OCR text (most semantically
    # reliable when the label itself is legible AND adjacent to its
    # number in the OCR output)
    average = find_general_average(text)
    if average is not None:
        return average

    # Step 2: Column-based scan — tried BEFORE the grade-averaging mean.
    # See docstring above for why this ordering matters.
    if image is not None:
        average = find_average_from_column(image)
        if average is not None:
            return average

    # Step 3: Grade-averaging fallback — rough approximation, last resort.
    grades = extract_semester_grades(text)
    if len(grades) >= 3:
        return compute_average(grades)

    # Step 4: Absolute last resort — mean of every grade found anywhere
    grades = extract_grades(text)
    if len(grades) == 0:
        return None

    return compute_average(grades)