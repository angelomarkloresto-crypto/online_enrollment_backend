import cv2
import numpy as np
import platform

try:
    import pytesseract
    # Only hardcode the Windows path when actually on Windows — this file
    # previously forced the Windows path unconditionally, which breaks
    # pytesseract on any Linux/macOS deployment (staging servers, CI, etc.)
    # even though tesseract was installed and on PATH there.
    if platform.system() == "Windows":
        pytesseract.pytesseract.tesseract_cmd = r"C:\Program Files\Tesseract-OCR\tesseract.exe"
    TESSERACT_AVAILABLE = True
except Exception:
    TESSERACT_AVAILABLE = False


def rotate_image(image, angle):
    """Rotate image by 0, 90, 180, or 270 degrees."""
    if angle == 90:
        return cv2.rotate(image, cv2.ROTATE_90_CLOCKWISE)
    elif angle == 180:
        return cv2.rotate(image, cv2.ROTATE_180)
    elif angle == 270:
        return cv2.rotate(image, cv2.ROTATE_90_COUNTERCLOCKWISE)
    return image


def auto_rotate(image):
    """
    Auto-detect and correct image rotation.
    Handles portrait (90/270) and upside-down (180) images.

    Method 1: Tesseract OSD — fast and accurate when it works.
    Method 2: Brute-force all 4 rotations — picks the one
              with the most readable OCR text.
    """
    if not TESSERACT_AVAILABLE:
        return image

    # Method 1: Tesseract OSD
    try:
        gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
        osd  = pytesseract.image_to_osd(
            gray,
            output_type=pytesseract.Output.DICT,
            config="--psm 0"
        )
        angle = osd.get("rotate", 0)
        conf  = osd.get("orientation_conf", 0)

        if conf >= 1.5:
            return rotate_image(image, angle)
    except Exception:
        pass

    # Method 2: Brute force
    best_len   = 0
    best_image = image

    for angle in [0, 90, 180, 270]:
        rotated = rotate_image(image, angle)
        try:
            gray = cv2.cvtColor(rotated, cv2.COLOR_BGR2GRAY)
            text = pytesseract.image_to_string(
                gray, config="--oem 3 --psm 6"
            )
            count = sum(1 for c in text if c.isalnum())
            if count > best_len:
                best_len   = count
                best_image = rotated
        except Exception:
            continue

    return best_image


# Fixed-percentage cropping was WRONG: verified via testing that a report
# card photo without a second table on the same page (e.g. a tighter crop,
# or a JHS card without a side-by-side Core Values table) gets its actual
# grades table sliced through by a blind 58% cut, destroying the exact
# column with the answer in it — this is what caused "unable to detect"
# rather than just a wrong number. Detecting whether a second table
# genuinely exists, and only cropping when it does, fixes that.

def find_table_gutter(image):
    """
    Finds a genuine vertical gutter (gap between two side-by-side tables)
    using RELATIVE valley detection instead of an absolute brightness
    threshold. A real scanned/photographed page has background noise
    everywhere (paper texture, shadows, JPEG artifacts) so a gutter is
    never truly blank — just relatively much emptier than the table
    content on either side of it. An absolute "< 1% dark pixels" cutoff
    was tested and never triggered on a real photo for exactly this
    reason; this compares each column's darkness to the local median
    instead.

    Returns the x-position to crop at, or None if no clear gutter is
    found (meaning: don't crop, this looks like a single full-width
    table).
    """
    gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)
    h, w = gray.shape
    dark_mask = gray < 128
    col_density = dark_mask.sum(axis=0).astype(float) / h

    # Smooth to reduce column-to-column noise spikes before looking
    # for a valley
    kernel_size = 25
    kernel = np.ones(kernel_size) / kernel_size
    smoothed = np.convolve(col_density, kernel, mode="same")

    # Only search the middle band where a genuine inter-table gutter
    # would plausibly sit — avoids false positives from ordinary
    # within-table cell borders near the page edges.
    search_start = int(w * 0.42)
    search_end = int(w * 0.75)
    window = smoothed[search_start:search_end]

    if len(window) == 0:
        return None

    min_idx = int(np.argmin(window))
    min_val = window[min_idx]
    median_val = float(np.median(window))

    # A genuine gutter's darkness should be well below the surrounding
    # median (empirically: real gutter ~0.35x median, ordinary table
    # noise stays close to 1x median) — 0.55x is a safe middle ground.
    is_real_gutter = median_val > 0 and min_val < median_val * 0.55
    if is_real_gutter:
        return search_start + min_idx
    return None


def crop_to_grades_table(image):
    """
    Crops out the right-side 'Core Values / Learner's Observed Values'
    table IF ONE ACTUALLY EXISTS in this photo, keeping only the
    left-side grades table. If no second table is detected, returns the
    image unchanged — cropping a single full-width table would cut off
    real content instead of removing contamination.

    Why the crop matters when there IS a second table: Tesseract's
    --psm 6 treats the page as ONE uniform text block and reads
    left-to-right across BOTH side-by-side tables on the same
    horizontal band. That interleaves grade numbers with unrelated
    Core Values text mid-line, which was causing wrong averages to get
    picked up — not a flaw in the average-parsing regex itself.
    """
    gutter_x = find_table_gutter(image)
    if gutter_x is None:
        return image
    return image[:, 0:gutter_x]


def preprocess_image(image):
    """
    Full preprocessing pipeline before OCR.
    Returns: (success: bool, processed_image, message: str)
    """
    if image is None:
        return False, None, "Unable to read image."

    # 1. Auto-rotate (fixes portrait and inverted captures)
    image = auto_rotate(image)

    # 2. Upscale small images for better OCR
    height, width = image.shape[:2]
    if width < 1600:
        scale = 1600 / width
        image = cv2.resize(
            image, None,
            fx=scale, fy=scale,
            interpolation=cv2.INTER_CUBIC
        )

    # 3. Crop out the Core Values table (see crop_to_grades_table above)
    image = crop_to_grades_table(image)

    # 4. Grayscale
    gray = cv2.cvtColor(image, cv2.COLOR_BGR2GRAY)

    # 5. Denoise
    gray = cv2.GaussianBlur(gray, (3, 3), 0)

    # 6. Contrast enhancement — CLAHE (local/adaptive) instead of
    # equalizeHist (global). Verified via testing: equalizeHist stretches
    # contrast across the WHOLE image using one histogram, which massively
    # amplifies uneven lighting/shadow and JPEG compression texture on a
    # photographed page into black speckle noise. CLAHE adapts per-region,
    # so it sharpens actual text without blowing up background noise the
    # same way.
    clahe = cv2.createCLAHE(clipLimit=2.0, tileGridSize=(8, 8))
    gray = clahe.apply(gray)

    # 7. NOTE: we intentionally do NOT hard-binarize (threshold to pure
    # black/white) here anymore. Testing showed Tesseract's own internal
    # binarization handles this image better than our global OTSU pass did
    # — OTSU picks ONE global cutoff for the whole page, which is a poor
    # fit for a photo with uneven lighting across it. Passing Tesseract a
    # clean grayscale image and letting it binarize per-region internally
    # produced visibly cleaner, more consistent OCR text in testing.
    processed = gray

    # 8. Reject blurry images
    variance = cv2.Laplacian(processed, cv2.CV_64F).var()
    if variance < 50:
        return False, None, "Image is too blurry. Please take a clearer photo."

    return True, processed, "OK"