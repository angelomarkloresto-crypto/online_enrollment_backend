import sys

from PIL import Image, ImageOps


def main():
    if len(sys.argv) != 3:
        raise ValueError("Source and destination image paths are required.")

    source_path, destination_path = sys.argv[1:]
    with Image.open(source_path) as source:
        image = ImageOps.exif_transpose(source).convert("RGB")
        image.thumbnail((2800, 2800), Image.Resampling.LANCZOS)
        image.save(
            destination_path,
            format="JPEG",
            quality=88,
            optimize=True,
        )


if __name__ == "__main__":
    try:
        main()
    except Exception as error:
        print(f"Image preparation error: {error}", file=sys.stderr)
        sys.exit(1)
