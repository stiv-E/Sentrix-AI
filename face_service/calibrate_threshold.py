from __future__ import annotations

import argparse
from dataclasses import dataclass
from pathlib import Path
import sys

import cv2
import numpy as np

ROOT = Path(__file__).resolve().parent.parent
if str(ROOT) not in sys.path:
    sys.path.insert(0, str(ROOT))

from face_service import app as face_app


IMAGE_EXTENSIONS = {".jpg", ".jpeg", ".png", ".webp"}
AMBIGUITY_MARGIN = 0.02


class CalibrationError(Exception):
    pass


@dataclass(frozen=True)
class CalibrationResult:
    genuine_count: int
    unknown_count: int
    misidentified_count: int
    ambiguous_genuine_count: int
    minimum_genuine_score: float | None
    maximum_unknown_score: float | None
    candidate_threshold: float | None
    reason: str | None


def cosine_similarity(left: list[float], right: list[float]) -> float:
    if len(left) != 128 or len(right) != 128:
        raise CalibrationError("Face embeddings must each contain 128 values.")

    dot = sum(a * b for a, b in zip(left, right))
    left_norm = sum(value * value for value in left)
    right_norm = sum(value * value for value in right)
    if left_norm <= 0 or right_norm <= 0:
        raise CalibrationError("A face embedding has an invalid vector norm.")
    return dot / (left_norm * right_norm) ** 0.5


def analyze_embeddings(
    gallery: dict[str, list[float]],
    probes: list[tuple[str | None, list[float]]],
) -> CalibrationResult:
    if not gallery:
        raise CalibrationError("At least one gallery image is required.")

    genuine_scores: list[float] = []
    unknown_scores: list[float] = []
    misidentified_count = 0
    ambiguous_genuine_count = 0

    for expected_identity, embedding in probes:
        ranked = sorted(
            (
                (cosine_similarity(embedding, reference), identity)
                for identity, reference in gallery.items()
            ),
            reverse=True,
        )
        best_score, best_identity = ranked[0]
        second_best_score = ranked[1][0] if len(ranked) > 1 else -1.0
        margin = best_score - second_best_score

        if expected_identity is None:
            unknown_scores.append(best_score)
        elif best_identity != expected_identity:
            misidentified_count += 1
        elif margin < AMBIGUITY_MARGIN:
            ambiguous_genuine_count += 1
        else:
            genuine_scores.append(best_score)

    minimum_genuine = min(genuine_scores) if genuine_scores else None
    maximum_unknown = max(unknown_scores) if unknown_scores else None
    candidate = None

    if not genuine_scores:
        reason = "No genuine probe was correctly identified with an unambiguous margin."
    elif misidentified_count or ambiguous_genuine_count:
        reason = "At least one genuine probe was misidentified or ambiguous."
    elif not unknown_scores:
        reason = "No probes from people absent from the gallery were provided."
    elif maximum_unknown >= minimum_genuine:
        reason = "Unknown and genuine scores overlap; this sample set has no separating threshold."
    else:
        midpoint = (maximum_unknown + minimum_genuine) / 2
        if 0 <= midpoint <= 1:
            candidate = midpoint
            reason = None
        else:
            reason = "The separating midpoint is outside PHP's accepted threshold range of 0 to 1."

    return CalibrationResult(
        genuine_count=len(genuine_scores),
        unknown_count=len(unknown_scores),
        misidentified_count=misidentified_count,
        ambiguous_genuine_count=ambiguous_genuine_count,
        minimum_genuine_score=minimum_genuine,
        maximum_unknown_score=maximum_unknown,
        candidate_threshold=candidate,
        reason=reason,
    )


def _image_files(directory: Path) -> list[Path]:
    if not directory.is_dir():
        raise CalibrationError(f"Directory does not exist: {directory}")

    files = sorted(directory.iterdir())
    invalid = [
        path for path in files
        if not path.is_file() or path.suffix.lower() not in IMAGE_EXTENSIONS
    ]
    if invalid:
        raise CalibrationError(
            f"Expected only JPEG, PNG, or WebP image files in {directory}; "
            f"invalid entry: {invalid[0].name}"
        )
    if not files:
        raise CalibrationError(f"No images found in {directory}")
    return files


def _embedding_from_file(path: Path) -> list[float]:
    try:
        size = path.stat().st_size
        if size < 1 or size > face_app.MAX_IMAGE_BYTES:
            raise CalibrationError(f"Image must be between 1 byte and 10 MB: {path}")
        content = path.read_bytes()
    except OSError as error:
        raise CalibrationError(f"Could not read image: {path}") from error

    image = cv2.imdecode(np.frombuffer(content, dtype=np.uint8), cv2.IMREAD_COLOR)
    if image is None:
        raise CalibrationError(f"Unsupported or invalid image: {path}")
    height, width = image.shape[:2]
    if width * height > face_app.MAX_IMAGE_PIXELS:
        raise CalibrationError(f"Image dimensions are too large: {path}")

    status, embedding = face_app._extract_embedding(image)
    if status != "ok" or embedding is None:
        raise CalibrationError(f"Expected exactly one face in {path}; got {status}.")
    return embedding


def _load_samples(
    gallery_dir: Path,
    probes_dir: Path,
) -> tuple[dict[str, list[float]], list[tuple[str | None, list[float]]]]:
    gallery: dict[str, list[float]] = {}
    gallery_labels: dict[str, str] = {}
    for path in _image_files(gallery_dir):
        key = path.stem.casefold()
        if key in gallery_labels:
            raise CalibrationError(f"Gallery labels must be unique: {path.stem}")
        gallery_labels[key] = path.stem
        gallery[path.stem] = _embedding_from_file(path)

    if not probes_dir.is_dir():
        raise CalibrationError(f"Directory does not exist: {probes_dir}")
    probe_folders = sorted(path for path in probes_dir.iterdir() if path.is_dir())
    if not probe_folders or any(path.is_file() for path in probes_dir.iterdir()):
        raise CalibrationError(
            "The probes directory must contain identity subdirectories only."
        )

    probes: list[tuple[str | None, list[float]]] = []
    for folder in probe_folders:
        key = folder.name.casefold()
        identity = gallery_labels.get(key)
        for path in _image_files(folder):
            probes.append((identity, _embedding_from_file(path)))
    return gallery, probes


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(
        description="Measure local face-match score separation; does not change .env."
    )
    parser.add_argument("--gallery", required=True, type=Path)
    parser.add_argument("--probes", required=True, type=Path)
    arguments = parser.parse_args(argv)

    try:
        gallery, probes = _load_samples(arguments.gallery, arguments.probes)
        result = analyze_embeddings(gallery, probes)
    except (CalibrationError, face_app.HTTPException) as error:
        detail = getattr(error, "detail", str(error))
        print(f"Calibration failed: {detail}", file=sys.stderr)
        return 2

    print(f"Gallery identities: {len(gallery)}")
    print(f"Genuine probes correctly matched: {result.genuine_count}")
    print(f"Unknown probes: {result.unknown_count}")
    print(f"Genuine probes misidentified: {result.misidentified_count}")
    print(f"Genuine probes ambiguous under the PHP 0.02 margin: {result.ambiguous_genuine_count}")
    if result.minimum_genuine_score is not None:
        print(f"Lowest genuine score: {result.minimum_genuine_score:.6f}")
    if result.maximum_unknown_score is not None:
        print(f"Highest unknown score: {result.maximum_unknown_score:.6f}")

    if result.candidate_threshold is None:
        print(f"No threshold recommendation: {result.reason}")
        return 1

    print(f"Candidate threshold (midpoint of observed gap): {result.candidate_threshold:.6f}")
    print("Review with more representative consented samples before setting FACE_MATCH_THRESHOLD.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
