#!/usr/bin/env python3
"""
Lightweight content detector producing a probability score in [0,1] and a label.

Minimal dependencies. Uses filename, file metadata, and optional content features.
Optionally uses a real ML model for images if an ONNX model exists at ml/models/image_detector.onnx.

Usage (CLI):
  python ml/detector.py --path <file_path> --type <image|video|audio>

Output (JSON to stdout):
    {"label": "ai_suspected|ai_not_suspected", "score": 0.73, "model_version": "heuristic_v2|onnx_image_v1"}
"""

import argparse
import json
import os
import sys
import hashlib
import math
import mimetypes
from typing import Optional

try:
    # Optional: Pillow for image size/EXIF
    from PIL import Image, ExifTags  # type: ignore
    _HAS_PIL = True
except Exception:
    _HAS_PIL = False

try:
    import onnxruntime as ort  # type: ignore
    import numpy as np  # type: ignore
    _HAS_ONNX = True
except Exception:
    _HAS_ONNX = False


def clamp(value: float, low: float = 0.0, high: float = 1.0) -> float:
    return max(low, min(high, value))


def sigmoid(x: float) -> float:
    try:
        return 1.0 / (1.0 + math.exp(-x))
    except OverflowError:
        return 0.0 if x < 0 else 1.0


def extract_basic_features(file_path: str, file_type: str) -> dict:
    stats = os.stat(file_path)
    size_bytes = stats.st_size
    name = os.path.basename(file_path).lower()

    # Very simple token features from filename
    tokens = [t for t in _split_tokens(name) if t]
    suspicious_tokens = {
        "ai", "gen", "generated", "stable", "midjourney", "sdxl", "dalle",
        "sora", "fake", "deepfake", "synth", "model", "render", "cgi",
    }
    num_suspicious = sum(1 for t in tokens if t in suspicious_tokens)

    # Extension mapping
    ext = os.path.splitext(name)[1].lstrip(".")

    # Size buckets per type (rough heuristics)
    if file_type == "image":
        size_bucket = _bucket(size_bytes, [64_000, 256_000, 1_000_000, 4_000_000, 12_000_000])
    elif file_type == "audio":
        size_bucket = _bucket(size_bytes, [128_000, 1_000_000, 5_000_000, 20_000_000, 80_000_000])
    elif file_type == "text":
        size_bucket = _bucket(size_bytes, [1_000, 5_000, 20_000, 100_000, 500_000])
    else:  # video or other
        size_bucket = _bucket(size_bytes, [500_000, 5_000_000, 25_000_000, 100_000_000, 400_000_000])

    # Hash-derived pseudo randomness to avoid same-score ties
    h = hashlib.sha256()
    h.update(name.encode("utf-8"))
    h.update(str(size_bytes).encode("utf-8"))
    hash_float = int.from_bytes(h.digest()[:4], "big") / float(2**32)

    return {
        "size_bytes": size_bytes,
        "size_bucket": size_bucket,
        "ext": ext,
        "num_tokens": len(tokens),
        "num_suspicious_tokens": num_suspicious,
        "hash_float": hash_float,
    }


def _file_entropy(file_path: str, sample_bytes: int = 65536) -> Optional[float]:
    try:
        total = 0
        hist = [0] * 256
        with open(file_path, "rb") as f:
            data = f.read(sample_bytes)
            if not data:
                return None
            total = len(data)
            for b in data:
                hist[b] += 1
        ent = 0.0
        for c in hist:
            if c == 0:
                continue
            p = c / total
            ent -= p * math.log(p, 2)
        return ent
    except Exception:
        return None


def _image_features(file_path: str) -> dict:
    feats: dict = {
        "img_width": None,
        "img_height": None,
        "has_exif": None,
    }
    if not _HAS_PIL:
        return feats
    try:
        with Image.open(file_path) as im:
            feats["img_width"], feats["img_height"] = im.size
            try:
                exif = im.getexif() if hasattr(im, "getexif") else None
                feats["has_exif"] = bool(exif and len(exif) > 0)
            except Exception:
                feats["has_exif"] = None
    except Exception:
        pass
    return feats


def _bucket(value: int, thresholds: list[int]) -> int:
    b = 0
    for t in thresholds:
        if value >= t:
            b += 1
        else:
            break
    return b


def _split_tokens(text: str) -> list[str]:
    seps = ["_", "-", ".", " "]
    tokens = [text]
    for s in seps:
        tokens = sum((t.split(s) for t in tokens), [])
    return [t for t in tokens if t]


def score_from_features(features: dict, file_type: str) -> float:
    # Linear combination + sigmoid as a simple interpretable baseline
    w = 0.0
    w += 0.9 * min(3, features["num_suspicious_tokens"])  # strong indicator
    w += 0.15 * features["size_bucket"]  # certain sizes common in generations

    # Extension prior
    ext = features["ext"]
    if file_type == "image" and ext in {"png", "webp"}:
        w += 0.25
    if file_type == "video" and ext in {"mp4", "webm", "mov"}:
        w += 0.1
    if file_type == "audio" and ext in {"wav"}:  # raw renders
        w += 0.15
    if file_type == "text" and ext in {"txt"}:
        w += 0.05

    # small regularization noise from hash to diversify scores
    w += (features["hash_float"] - 0.5) * 0.2

    # Bias per type (placeholder priors)
    if file_type == "image":
        w += 0.05
    elif file_type == "video":
        w += 0.0
    elif file_type == "audio":
        w -= 0.05
    elif file_type == "text":
        w += 0.1  # Text has higher baseline AI suspicion

    ent = features.get("entropy")
    if ent is not None:
        w += (ent - 5.0) * 0.05

    if file_type == "image":
        width = features.get("img_width")
        height = features.get("img_height")
        has_exif = features.get("has_exif")
        if width and height and (width * height) >= (1024 * 1024):
            w += 0.05
        if has_exif is False:
            w += 0.1
    elif file_type == "text":
        ai_indicators = features.get("ai_indicators", 0)
        text_length = features.get("text_length", 0)
        word_count = features.get("word_count", 0)
        
        # Strong indicator: AI-specific phrases found
        w += ai_indicators * 0.3
        
        # Very short or very long texts are more suspicious
        if text_length > 0:
            if text_length < 50 or text_length > 5000:
                w += 0.2
            
        # Average word length (AI tends to use more varied vocabulary)
        if word_count > 0 and text_length > 0:
            avg_word_length = text_length / word_count
            if avg_word_length > 6:  # Longer average words
                w += 0.1

    score = sigmoid(w)
    return clamp(score)


def label_from_score(score: float) -> str:
    return "ai_suspected" if score >= 0.6 else "ai_not_suspected"


def _analyze_text_content(file_path: str) -> dict:
    """Analyze text content for AI-generated patterns."""
    try:
        with open(file_path, 'r', encoding='utf-8', errors='ignore') as f:
            text = f.read()
    except Exception:
        return {"text_length": 0, "ai_indicators": 0}
    
    text_length = len(text)
    words = text.split()
    word_count = len(words)
    
    # Look for AI-generated text patterns
    ai_indicators = 0
    
    # Common AI text patterns
    ai_phrases = [
        "as an ai", "i am an ai", "as a language model", "i'm a language model",
        "i don't have personal", "i cannot", "i can't provide", "i'm not able to",
        "it's important to note", "it's worth noting", "please note that",
        "in conclusion", "to summarize", "in summary", "furthermore",
        "however, it's important", "that being said", "it's crucial to"
    ]
    
    text_lower = text.lower()
    for phrase in ai_phrases:
        if phrase in text_lower:
            ai_indicators += 2
    
    # Check for repetitive patterns (AI often repeats structures)
    sentences = text.split('.')
    if len(sentences) > 3:
        sentence_starts = [s.strip()[:20] for s in sentences if s.strip()]
        unique_starts = len(set(sentence_starts))
        if unique_starts < len(sentence_starts) * 0.7:  # High repetition
            ai_indicators += 1
    
    # Check for overly formal/structured language
    formal_indicators = ["furthermore", "moreover", "therefore", "consequently", "nevertheless"]
    formal_count = sum(1 for word in formal_indicators if word in text_lower)
    if formal_count > len(words) * 0.02:  # More than 2% formal words
        ai_indicators += 1
    
    return {
        "text_length": text_length,
        "word_count": word_count,
        "ai_indicators": ai_indicators
    }


def _detect_image_with_onnx(file_path: str) -> Optional[dict]:
    if not (_HAS_ONNX and _HAS_PIL):
        return None
    # Locate model relative to this file: ml/models/image_detector.onnx
    script_dir = os.path.dirname(os.path.abspath(__file__))
    model_path = os.path.join(script_dir, "models", "image_detector.onnx")
    if not os.path.exists(model_path):
        return None
    try:
        sess = ort.InferenceSession(model_path, providers=["CPUExecutionProvider"])
        input_name = sess.get_inputs()[0].name
        # Preprocess to (1,3,224,224) float32 0..1
        with Image.open(file_path) as im:
            im = im.convert("RGB")
            im = im.resize((224, 224))
            arr = np.asarray(im).astype("float32") / 255.0  # HWC
            arr = np.transpose(arr, (2, 0, 1))  # CHW
            arr = np.expand_dims(arr, 0)  # NCHW
        outputs = sess.run(None, {input_name: arr})
        if not outputs:
            return None
        out = outputs[0]
        # Convert to probability
        try:
            out = np.array(out)
            score = None
            if out.ndim == 2 and out.shape[0] == 1:
                if out.shape[1] == 1:
                    x = float(out[0, 0])
                    score = 1.0 / (1.0 + math.exp(-x))
                else:
                    logits = out[0]
                    logits = logits - float(np.max(logits))
                    probs = np.exp(logits)
                    probs = probs / float(np.sum(probs))
                    score = float(probs[1]) if probs.shape[0] > 1 else float(probs[0])
            elif out.ndim == 1:
                if out.shape[0] == 1:
                    x = float(out[0])
                    score = 1.0 / (1.0 + math.exp(-x))
                else:
                    logits = out - float(np.max(out))
                    probs = np.exp(logits)
                    probs = probs / float(np.sum(probs))
                    score = float(probs[1]) if probs.shape[0] > 1 else float(probs[0])
            if score is None:
                return None
        except Exception:
            return None
        score = clamp(float(score))
        return {
            "label": label_from_score(score),
            "score": round(score, 4),
            "model_version": "onnx_image_v1",
        }
    except Exception:
        return None


def detect(file_path: str, file_type: str) -> dict:
    # Try real ML for images first
    if file_type == "image":
        ml = _detect_image_with_onnx(file_path)
        if ml is not None:
            return ml
    features = extract_basic_features(file_path, file_type)
    mime_guess, _ = mimetypes.guess_type(file_path)
    features["mime_guess"] = mime_guess
    features["entropy"] = _file_entropy(file_path)
    if file_type == "image":
        features.update(_image_features(file_path))
    elif file_type == "text":
        features.update(_analyze_text_content(file_path))

    score = score_from_features(features, file_type)
    label = label_from_score(score)
    return {"label": label, "score": round(float(score), 4), "model_version": "heuristic_v2"}


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description="Lightweight AI detector")
    parser.add_argument("--path", required=True, help="Path to file")
    parser.add_argument("--type", choices=["image", "video", "audio", "text"], required=True)
    args = parser.parse_args(argv)

    if not os.path.exists(args.path) or not os.path.isfile(args.path):
        print(json.dumps({"error": "file_not_found"}))
        return 2

    try:
        out = detect(args.path, args.type)
        print(json.dumps(out))
        return 0
    except Exception as exc:  # pragma: no cover
        print(json.dumps({"error": str(exc)}))
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))


