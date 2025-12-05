# AI Detector System – Precise Process Flows (v2)

This document provides precise, implementation-aligned flows for the app based on your codebase. It maps each step to the actual PHP and Python files and clarifies inputs, outputs, states, and error paths.

Legend: Rounded = page/process, Cylinder = DB, Doc = file, Dotted = optional path.

## 1) End‑to‑End Navigation and Processing
```mermaid
flowchart LR
        subgraph Auth
            UM[User Management] --> AC[Account Creation]
            AC --> HD[Home Dashboard]
        end

        HD --> SMT{Select Media Type}
        SMT -->|Text| TP[Paste/Type Text]
        SMT -->|Image/Video/Audio| FU[File Upload]

        %% Text path (synchronous)
        TP --> ST[Sync Text Detection]
        ST --> DB[(MySQL Storage)]

        %% File path (async)
        FU --> AJ[Async Job Create]
        AJ --> QW[Worker Processes]
        QW --> DB

        DB --> SU[Status & History]
        SU --> NT[Notifications]
        SU --> HD
```

Key mapping
- User pages: `Login.php`, `Register.php`, `homepage.php`, `upload.php`
- Text path: `upload.php` → `ml/sentence_detector.py`
- File path: `detect_text_async.php` → `worker_detect.php` → `ml/detector.py`
- Persistence/UI: `db.php`, `history.php`, `detections_history.php`, `notification_history.php`

## 2) Synchronous Text Detection – Exact Call Path
```mermaid
sequenceDiagram
        participant U as Browser
        participant PHP as upload.php (text)
        participant PY as ml/sentence_detector.py
        participant DB as MySQL

        U->>PHP: POST text_content + csrf_token
        PHP->>PHP: validate; write temp file (sys_get_temp_dir())
        note right of PHP: Python resolution order:<br/>.venv/Scripts/python.exe → py → python → python3
        PHP->>PY: exec "python sentence_detector.py --path <tmp> --type text --detailed"
        PY-->>PHP: JSON {label, score, model_version, sentence_analysis}
        PHP->>DB: INSERT detection (+optional sentences)
        PHP-->>U: Render result + sentence highlighting

        alt error/timeout
            PY-->>PHP: {error: ..., stderr}
            PHP-->>U: Friendly error + guidance
        end
```

Inputs/Outputs
- Input: raw text (UTF‑8), minimum 2 sentences recommended
- Output (success): label ai_suspected|ai_not_suspected, score 0..1, model_version, optional sentence_analysis
- Output (error): { error, details }

## 3) Asynchronous Upload Worker – Detailed
```mermaid
sequenceDiagram
        participant U as Browser
        participant API as detect_text_async.php
        participant DB as MySQL
        participant WK as worker_detect.php
        participant ML as ml/detector.py

        U->>API: POST file (image/video/audio)
        API->>DB: INSERT job(status=QUEUED, media_type, path)
        API-->>U: { job_id }
        par browser polling
            U->>API: GET get_detection_status.php?job_id
            API-->>U: { status:[QUEUED|PROCESSING|DONE|FAILED], ... }
        and worker loop
            WK->>DB: FETCH next QUEUED job → mark PROCESSING
            WK->>ML: run detector.py --type [image|video|audio] --path <file>
            ML-->>WK: JSON result / error
            WK->>DB: UPDATE job (DONE/FAILED) + store result
        end
```

Status progression
- QUEUED → PROCESSING → DONE | FAILED | TIMEOUT
- Notifications are sent when transitioning to DONE/FAILED

## 4) Data Flow Overview (Level 1)
```mermaid
flowchart TB
    subgraph UI[Web UI]
        U[User]
    end
    subgraph S[Server (PHP)]
        UPHP[upload.php]
        ASYNC[detect_text_async.php]
        STAT[get_detection_status.php]
        WORKER[worker_detect.php]
    end
    subgraph PY[Python]
        SD[sentence_detector.py]
        DET[detector.py]
    end
    DB[(MySQL)]
    FS[(uploads/ file store)]

    U --> UPHP
    U --> ASYNC
    ASYNC --> FS
    UPHP --> SD
    WORKER --> DET
    SD --> DB
    DET --> DB
    STAT --> DB
    DB --> STAT
    DB --> UPHP
```

## 5) Entity Relationships (ER)
```mermaid
erDiagram
    USERS ||--o{ UPLOADS : has
    USERS ||--o{ NOTIFICATIONS : receives
    UPLOADS ||--o{ DETECTIONS : produces
    DETECTIONS ||--o{ SENTENCES : contains
    APIREQUESTS }o--|| USERS : by

    USERS {
        int id PK
        varchar name
        varchar email
        varchar password_hash
        datetime created_at
    }
    UPLOADS {
        int id PK
        int user_id FK
        enum media_type
        varchar path
        datetime created_at
    }
    DETECTIONS {
        int id PK
        int upload_id NULL FK
        text label
        float score
        varchar model_version
        datetime created_at
    }
    SENTENCES {
        int detection_id FK
        int idx
        text text
        float ai_probability
        text indicators
    }
    NOTIFICATIONS {
        int id PK
        int user_id FK
        varchar type
        text message
        enum status
        datetime created_at
    }
    APIREQUESTS {
        int id PK
        varchar route
        enum status
        int latency_ms
        datetime created_at
    }
```

## 6) Detection Job State Machine
```mermaid
stateDiagram-v2
        [*] --> CREATED
        CREATED --> QUEUED
        QUEUED --> PROCESSING
        PROCESSING --> DONE
        PROCESSING --> FAILED
        PROCESSING --> TIMEOUT
        DONE --> NOTIFIED
        FAILED --> NOTIFIED
        TIMEOUT --> NOTIFIED
        NOTIFIED --> [*]
```

## 7) API and CLI Contracts

Text (sync) – `upload.php` → `ml/sentence_detector.py`
- CLI: `.venv/Scripts/python.exe ml/sentence_detector.py --path <tempfile> --type text --detailed`
- Success JSON (example)
```json
{
        "label": "ai_not_suspected",
    "score": 0.31,
    "model_version": "sentence_analyzer_v1.0",
    "sentence_analysis": {
        "overall_analysis": {"ai_probability": 0.31, "classification": "Likely human-written"},
        "document_metrics": {"total_sentences": 8},
        "sentence_analysis": [
            {"sentence_index": 0, "ai_probability": 0.12, "indicators": []}
        ]
    }
}
```

Async upload – `detect_text_async.php`
- Request: multipart/form-data (file, media_type, user_id)
- Response: `{ "job_id": "...", "status": "QUEUED" }`

Status – `get_detection_status.php?job_id=<id>`
- Response: `{ "job_id": "...", "status": "PROCESSING" | "DONE" | "FAILED", "result": { ...optional... } }`

## 8) Error Handling & Timeouts
- Validation failures: return error to UI, do not enqueue/run detector.
- Python resolution order ensures local venv first; if missing, falls back to system Python.
- Text detection timeout target ~10s; on timeout, show friendly message and keep UI responsive.
- All stderr/stdout captured; store minimal diagnostics if needed.

## 9) Code Mapping (Step → File)
- Login/Register: `Login.php`, `Register.php`
- Dashboard/Upload UI: `homepage.php`, `upload.php`, `upload.css`
- Sync text detect: `upload.php` → `ml/sentence_detector.py`
- Async uploads: `detect_text_async.php` → `worker_detect.php` → `ml/detector.py`
- Persistence: `db.php`, `schema.sql`
- History/Analytics: `detections_history.php`, `notification_history.php`, `analytics_dashboard.php`
- Notifications polling: `get_notifications.php`

---

Notes
- Text submission: Ctrl+Enter to analyze (sample buttons removed for cleaner UI).
- Text detection runs via `.venv/Scripts/python.exe` when available.
- Async jobs (if enabled) are picked up by `worker_detect.php` and stored to DB.
