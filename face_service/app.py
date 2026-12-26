from __future__ import annotations

import hmac
import os
from threading import Lock
from functools import lru_cache
from pathlib import Path

import cv2
import numpy as np
from dotenv import load_dotenv
from fastapi import FastAPI, File, Header, HTTPException, UploadFile


ROOT = Path(__file__).resolve().parent.parent
load_dotenv(ROOT / ".env")

MAX_IMAGE_BYTES = 10 * 1024 * 1024
MAX_IMAGE_PIXELS = 16_000_000
MAX_DETECTION_SIDE = 1280
MODELS_DIR = Path(os.getenv("FACE_MODELS_DIR", str(Path(__file__).parent / "models")))
YUNET_MODEL = MODELS_DIR / "face_detection_yunet_2023mar.onnx"
SFACE_MODEL = MODELS_DIR / "face_recognition_sface_2021dec.onnx"

app = FastAPI(title="SENTRIX Local Face Service", docs_url=None, redoc_url=None)
_model_lock = Lock()


def _authorized(token: str | None) -> None:
    expected = os.getenv("FACE_SERVICE_TOKEN", "").strip()
    if not expected:
        raise HTTPException(status_code=503, detail="Face service token is not configured.")
    if token is None or not hmac.compare_digest(token, expected):
        raise HTTPException(status_code=401, detail="Invalid face service token.")


@lru_cache(maxsize=1)
def _load_models():
    if not YUNET_MODEL.is_file() or not SFACE_MODEL.is_file():
        raise HTTPException(status_code=503, detail="Face model files are missing.")
    try:
        detector = cv2.FaceDetectorYN.create(
            str(YUNET_MODEL), "", (320, 320), 0.75, 0.3, 5000
        )
        recognizer = cv2.FaceRecognizerSF.create(str(SFACE_MODEL), "")
    except cv2.error as error:
        raise HTTPException(status_code=503, detail="Face models could not be loaded.") from error
    return detector, recognizer


def _extract_embedding(image: np.ndarray) -> tuple[str, list[float] | None]:
    with _model_lock:
        detector, recognizer = _load_models()
        height, width = image.shape[:2]
        scale = min(1.0, MAX_DETECTION_SIDE / max(width, height))
        if scale < 1.0:
            image = cv2.resize(
                image,
                (round(width * scale), round(height * scale)),
                interpolation=cv2.INTER_AREA,
            )
            height, width = image.shape[:2]
        detector.setInputSize((width, height))
        _, faces = detector.detect(image)

        if faces is None or len(faces) == 0:
            return "no_face", None
        if len(faces) != 1:
            return "multiple_faces", None

        aligned_face = recognizer.alignCrop(image, faces[0])
        feature = recognizer.feature(aligned_face).reshape(-1).astype(np.float32)
        if feature.size != 128 or not np.isfinite(feature).all():
            raise HTTPException(status_code=503, detail="Face model returned an invalid embedding.")
        return "ok", [float(value) for value in feature]


@app.get("/health")
def health():
    configured = (
        bool(os.getenv("FACE_SERVICE_TOKEN", "").strip())
        and YUNET_MODEL.is_file()
        and SFACE_MODEL.is_file()
    )
    ready = False
    if configured:
        try:
            with _model_lock:
                _load_models()
            ready = True
        except HTTPException:
            ready = False
    return {"ready": ready}


@app.post("/embed")
async def embed(
    image: UploadFile = File(...),
    x_sentrix_service_token: str | None = Header(default=None),
):
    _authorized(x_sentrix_service_token)
    content = await image.read(MAX_IMAGE_BYTES + 1)
    if not content or len(content) > MAX_IMAGE_BYTES:
        raise HTTPException(status_code=413, detail="Image must be between 1 byte and 10 MB.")

    decoded = cv2.imdecode(np.frombuffer(content, dtype=np.uint8), cv2.IMREAD_COLOR)
    if decoded is None:
        raise HTTPException(status_code=422, detail="The uploaded file is not a supported image.")
    height, width = decoded.shape[:2]
    if width * height > MAX_IMAGE_PIXELS:
        raise HTTPException(status_code=413, detail="Image dimensions are too large.")

    status, embedding = _extract_embedding(decoded)
    if status != "ok":
        return {"status": status}
    return {"status": "ok", "embedding": embedding}
