<?php

return [
    'python_binary' => env('FACE_VERIFICATION_PYTHON', '/opt/followme-face/bin/python'),
    'script' => base_path('scripts/face_embedding.py'),
    'detector_model' => env('FACE_DETECTOR_MODEL', '/opt/followme-face/models/face_detection_yunet_2023mar.onnx'),
    'recognition_model' => env('FACE_RECOGNITION_MODEL', '/opt/followme-face/models/face_recognition_sface_2021dec.onnx'),
    'minimum_similarity' => (float) env('FACE_VERIFICATION_THRESHOLD', 0.363),
    'enforcement_enabled' => (bool) env('FACE_VERIFICATION_ENFORCED', false),
    'consent_version' => '2026-12-15-v1',
    'pending_photo_expiry_days' => 7,
];
