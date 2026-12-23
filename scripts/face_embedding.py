#!/opt/followme-face/bin/python

import argparse
import json
import sys

import cv2
import numpy as np


def emit(status, embedding=None):
    result = {"status": status}
    if embedding is not None:
        result["embedding"] = embedding
    print(json.dumps(result, separators=(",", ":"), allow_nan=False))


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--image", required=True)
    parser.add_argument("--detector-model", required=True)
    parser.add_argument("--recognition-model", required=True)
    args = parser.parse_args()

    image_bytes = np.fromfile(args.image, dtype=np.uint8)
    image = cv2.imdecode(image_bytes, cv2.IMREAD_COLOR)
    if image is None or image.size == 0:
        emit("invalid_image")
        return 0
    if image.shape[0] * image.shape[1] > 20_000_000:
        emit("image_too_large")
        return 0

    detector = cv2.FaceDetectorYN.create(
        args.detector_model,
        "",
        (image.shape[1], image.shape[0]),
        0.9,
        0.3,
        5000,
    )
    _, faces = detector.detect(image)
    if faces is None or len(faces) == 0:
        emit("no_face")
        return 0
    if len(faces) != 1:
        emit("multiple_faces")
        return 0

    recognizer = cv2.FaceRecognizerSF.create(args.recognition_model, "")
    aligned_face = recognizer.alignCrop(image, faces[0])
    embedding = recognizer.feature(aligned_face).reshape(-1).astype(np.float64)
    if embedding.size != 128 or not np.isfinite(embedding).all():
        emit("invalid_embedding")
        return 2

    emit("ok", embedding.tolist())
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception:
        emit("processing_failed")
        sys.exit(2)
