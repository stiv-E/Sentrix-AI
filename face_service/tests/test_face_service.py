import unittest
import time
from concurrent.futures import ThreadPoolExecutor
from threading import Lock
from unittest.mock import patch

import numpy as np

from face_service import app as face_app
from face_service.calibrate_threshold import analyze_embeddings, cosine_similarity


class FaceThresholdCalibrationTests(unittest.TestCase):
    @staticmethod
    def vector(index):
        embedding = [0.0] * 128
        embedding[index] = 1.0
        return embedding

    def test_candidate_splits_genuine_and_unknown_probe_scores(self):
        gallery = {"person-01": self.vector(0)}
        probes = [
            ("person-01", self.vector(0)),
            (None, self.vector(1)),
        ]

        result = analyze_embeddings(gallery, probes)

        self.assertEqual(result.genuine_count, 1)
        self.assertEqual(result.unknown_count, 1)
        self.assertAlmostEqual(result.candidate_threshold, 0.5)

    def test_overlapping_scores_do_not_produce_a_candidate(self):
        gallery = {"person-01": self.vector(0)}
        probes = [
            ("person-01", self.vector(0)),
            (None, self.vector(0)),
        ]

        result = analyze_embeddings(gallery, probes)

        self.assertIsNone(result.candidate_threshold)
        self.assertIn("overlap", result.reason)

    def test_genuine_probe_misidentified_by_another_gallery_entry_is_reported(self):
        gallery = {
            "person-01": self.vector(0),
            "person-02": self.vector(1),
        }
        probes = [("person-01", self.vector(1))]

        result = analyze_embeddings(gallery, probes)

        self.assertEqual(result.misidentified_count, 1)
        self.assertIsNone(result.candidate_threshold)

    def test_ambiguous_genuine_probe_does_not_produce_a_candidate(self):
        near_match = [0.9999, 0.01414] + [0.0] * 126
        gallery = {"person-01": self.vector(0), "person-02": near_match}

        result = analyze_embeddings(
            gallery,
            [("person-01", self.vector(0)), (None, self.vector(1))],
        )

        self.assertEqual(result.ambiguous_genuine_count, 1)
        self.assertIsNone(result.candidate_threshold)

    def test_candidate_outside_php_threshold_range_is_rejected(self):
        gallery = {"person-01": self.vector(0)}
        negative_genuine = [-0.1, 1.0] + [0.0] * 126
        negative_unknown = [-1.0, 0.0] + [0.0] * 126

        result = analyze_embeddings(
            gallery,
            [("person-01", negative_genuine), (None, negative_unknown)],
        )

        self.assertIsNone(result.candidate_threshold)
        self.assertIn("range", result.reason)

    def test_cosine_similarity_matches_php_formula(self):
        self.assertAlmostEqual(
            cosine_similarity(self.vector(0), self.vector(0)),
            1.0,
        )


class FaceServiceTests(unittest.IsolatedAsyncioTestCase):
    async def test_embed_rejects_missing_service_token(self):
        upload = type("Upload", (), {"read": lambda self, size: None})()
        with patch.dict("os.environ", {"FACE_SERVICE_TOKEN": "secret"}):
            with self.assertRaises(face_app.HTTPException) as error:
                await face_app.embed(upload, None)
        self.assertEqual(error.exception.status_code, 401)

    async def test_embed_rejects_invalid_image(self):
        class Upload:
            async def read(self, size):
                return b"not an image"

        with patch.dict("os.environ", {"FACE_SERVICE_TOKEN": "secret"}):
            with self.assertRaises(face_app.HTTPException) as error:
                await face_app.embed(Upload(), "secret")
        self.assertEqual(error.exception.status_code, 422)

    async def test_embed_rejects_images_with_excessive_dimensions(self):
        class Upload:
            async def read(self, size):
                return b"image bytes"

        oversized_image = type("Image", (), {"shape": (5000, 5000, 3)})()
        with (
            patch.dict("os.environ", {"FACE_SERVICE_TOKEN": "secret"}),
            patch.object(face_app.cv2, "imdecode", return_value=oversized_image),
        ):
            with self.assertRaises(face_app.HTTPException) as error:
                await face_app.embed(Upload(), "secret")
        self.assertEqual(error.exception.status_code, 413)

    def test_multiple_faces_do_not_produce_an_embedding(self):
        detector = type("Detector", (), {"setInputSize": lambda self, size: None})()
        detector.detect = lambda image: (None, np.zeros((2, 15), dtype=np.float32))
        recognizer = object()

        with patch.object(face_app, "_load_models", return_value=(detector, recognizer)):
            status, embedding = face_app._extract_embedding(np.zeros((32, 32, 3), dtype=np.uint8))

        self.assertEqual(status, "multiple_faces")
        self.assertIsNone(embedding)

    def test_large_images_are_downscaled_before_detection(self):
        class Detector:
            input_size = None

            def setInputSize(self, size):
                self.input_size = size

            def detect(self, image):
                self.detected_shape = image.shape[:2]
                return None, np.zeros((1, 15), dtype=np.float32)

        class Recognizer:
            def alignCrop(self, image, face):
                return image

            def feature(self, image):
                return np.ones((1, 128), dtype=np.float32)

        detector = Detector()
        image = np.zeros((1200, 1600, 3), dtype=np.uint8)
        with patch.object(face_app, "_load_models", return_value=(detector, Recognizer())):
            status, embedding = face_app._extract_embedding(image)

        self.assertEqual(status, "ok")
        self.assertEqual(detector.input_size, (1280, 960))
        self.assertEqual(detector.detected_shape, (960, 1280))
        self.assertEqual(len(embedding), 128)

    def test_model_access_is_serialized_between_requests(self):
        class Detector:
            active_calls = 0
            maximum_active_calls = 0
            state_lock = Lock()

            def setInputSize(self, size):
                pass

            def detect(self, image):
                with self.state_lock:
                    self.active_calls += 1
                    self.maximum_active_calls = max(
                        self.maximum_active_calls, self.active_calls
                    )
                time.sleep(0.01)
                with self.state_lock:
                    self.active_calls -= 1
                return None, None

        detector = Detector()
        image = np.zeros((32, 32, 3), dtype=np.uint8)
        with patch.object(face_app, "_load_models", return_value=(detector, object())):
            with ThreadPoolExecutor(max_workers=4) as executor:
                results = list(executor.map(lambda _: face_app._extract_embedding(image), range(8)))

        self.assertEqual(detector.maximum_active_calls, 1)
        self.assertTrue(all(result == ("no_face", None) for result in results))


if __name__ == "__main__":
    unittest.main()
