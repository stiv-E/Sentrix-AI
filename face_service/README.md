# Local face service

This loopback-only service extracts one face embedding from an uploaded image. PHP encrypts the embedding before it is stored; uploaded enrollment and event images are not retained by this service.

## Setup on Windows

From the project root:

```powershell
py -3.12 -m venv face_service\.venv
face_service\.venv\Scripts\python.exe -m pip install -r face_service\requirements.txt
face_service\.venv\Scripts\python.exe face_service\download_models.py
face_service\.venv\Scripts\python.exe -m uvicorn face_service.app:app --host 127.0.0.1 --port 8765
```

Set `FACE_SERVICE_TOKEN` and `FACE_TEMPLATE_ENCRYPTION_KEY` in the root `.env`. Generate both values locally with:

```powershell
py -c "import base64,secrets; print('FACE_SERVICE_TOKEN=' + secrets.token_urlsafe(32)); print('FACE_TEMPLATE_ENCRYPTION_KEY=' + base64.b64encode(secrets.token_bytes(32)).decode())"
```

The encryption key must be base64 for exactly 32 random bytes. Do not commit `.env`. The service must stay bound to `127.0.0.1`; do not expose port 8765 to the LAN or internet.

The PHP integration intentionally accepts only a loopback service URL. Face matching is currently for PHP/XAMPP running on the same host; a PHP container or remote deployment needs a separately secured private service network before it can use this matcher.

The model download script fetches pinned YuNet (MIT) and SFace (Apache-2.0) model files from OpenCV Zoo. Model files are stored under `face_service/models/` and are not committed.

## Calibrating the match threshold

The local calibration script reads images directly and uses the same face models and cosine-similarity formula as the PHP matcher. It does not call an external service, save embeddings, change `.env`, or print individual scores.

Prepare a gallery with one reference image per consenting person and probe folders containing different photos of those people plus photos of people absent from the gallery:

```text
face_service\calibration\gallery\person-01.jpg
face_service\calibration\gallery\person-02.jpg
face_service\calibration\probes\person-01\test-1.jpg
face_service\calibration\probes\person-01\test-2.jpg
face_service\calibration\probes\person-02\test-1.jpg
face_service\calibration\probes\unknown\test-1.jpg
```

The gallery filename stem must match the folder name for a genuine probe. A probe folder whose name is not in the gallery is treated as unknown. Use several independent probes per person, including realistic camera, lighting, and pose variation. Keep this data local and delete it when calibration is complete.

For the closest comparison to production, use the same reference photos used to enroll the profiles. If those photos are unavailable, the script cannot read the encrypted database templates; use the gallery photos when re-enrolling before relying on its candidate threshold.

From the project root, run:

```powershell
face_service\.venv\Scripts\python.exe face_service\calibrate_threshold.py --gallery face_service\calibration\gallery --probes face_service\calibration\probes
```

The script reports aggregate scores and, only when this sample set separates genuine from unknown probes, a midpoint candidate. This is a starting point, not a guarantee: a small sample can be misleading. If it reports overlap, misidentification, or ambiguity, do not guess a threshold; collect representative samples or use an alternative verification method. Review the result before manually setting `FACE_MATCH_THRESHOLD` in the root `.env`.

## Matching notes

One and only one face must be detected in each image. Images with a longest side above 1280 pixels are downscaled before detection to keep YuNet's input size consistent. The service returns a 128-value embedding; PHP compares it only with encrypted templates for that property. Set `FACE_MATCH_THRESHOLD` to a calibrated value using consented, representative test images; matching fails closed when it is unset. A match can be wrong or fail under lighting, pose, camera, or demographic variation. This is a prototype signal, not proof of identity or a safe sole factor for unlocking a physical lock. Provide a human/alternative verification path and a way to delete consented profiles.

WhatsApp and Telegram notifications for an unknown face contain event text only. They do not include the captured face image or registered person's name.
