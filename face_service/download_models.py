from __future__ import annotations

import hashlib
import tempfile
import urllib.request
from pathlib import Path


COMMIT = "48b10fa505aeb51fbd127fc60a5c660040e823b7"
MODELS = {
    "face_detection_yunet_2023mar.onnx": (
        "models/face_detection_yunet/face_detection_yunet_2023mar.onnx",
        232_589,
        "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4",
    ),
    "face_recognition_sface_2021dec.onnx": (
        "models/face_recognition_sface/face_recognition_sface_2021dec.onnx",
        38_696_353,
        "0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79",
    ),
}


def main() -> None:
    destination = Path(__file__).parent / "models"
    destination.mkdir(parents=True, exist_ok=True)

    for filename, (repository_path, expected_size, expected_hash) in MODELS.items():
        output = destination / filename
        if output.is_file():
            existing_hash = hashlib.sha256(output.read_bytes()).hexdigest()
            if output.stat().st_size == expected_size and existing_hash == expected_hash:
                print(f"Already present: {filename}")
                continue

        url = (
            "https://media.githubusercontent.com/media/opencv/opencv_zoo/"
            f"{COMMIT}/{repository_path}"
        )
        request = urllib.request.Request(url, headers={"User-Agent": "SENTRIX-local-face-service"})
        with urllib.request.urlopen(request, timeout=60) as response:
            content = response.read()
        if (
            len(content) != expected_size
            or hashlib.sha256(content).hexdigest() != expected_hash
        ):
            raise RuntimeError(f"Downloaded model failed integrity verification: {filename}")

        with tempfile.NamedTemporaryFile(dir=destination, delete=False) as temporary:
            temporary.write(content)
            temporary_path = Path(temporary.name)
        temporary_path.replace(output)
        print(f"Downloaded: {filename}")


if __name__ == "__main__":
    main()
