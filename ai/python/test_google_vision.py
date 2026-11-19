import sys
from google.cloud import vision


def main():
    if len(sys.argv) < 2:
        print("Usage:")
        print("py test_google_vision.py <image_path>")
        return

    image_path = sys.argv[1]

    print("Loading image...")
    print(f"Image: {image_path}")

    # Create Google Vision client
    client = vision.ImageAnnotatorClient()

    # Read image
    with open(image_path, "rb") as image_file:
        content = image_file.read()

    image = vision.Image(content=content)

    print("Sending image to Google Cloud Vision...")
    
    # OCR for documents and handwriting
    response = client.document_text_detection(image=image)

    # Check API error
    if response.error.message:
        raise RuntimeError(
            f"Google Vision Error: {response.error.message}"
        )

    # Get complete OCR text
    full_text = response.full_text_annotation.text

    print("\n========================================")
    print("FULL OCR TEXT")
    print("========================================\n")

    print(full_text)

    print("\n========================================")
    print("DETECTED WORDS")
    print("========================================\n")

    # Print every detected word
    for page in response.full_text_annotation.pages:

        for block in page.blocks:

            for paragraph in block.paragraphs:

                for word in paragraph.words:

                    text = "".join(
                        symbol.text
                        for symbol in word.symbols
                    )

                    vertices = word.bounding_box.vertices

                    xs = [vertex.x for vertex in vertices]
                    ys = [vertex.y for vertex in vertices]

                    x = min(xs)
                    y = min(ys)

                    print(
                        f"{text!r} "
                        f"| x={x}, y={y} "
                        f"| confidence={word.confidence:.3f}"
                    )


if __name__ == "__main__":
    main()