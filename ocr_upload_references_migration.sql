BEGIN;

CREATE TABLE IF NOT EXISTS public.ocr_upload_references (
    filename VARCHAR(48) PRIMARY KEY,
    storage_reference VARCHAR(255) NOT NULL,
    student_id BIGINT DEFAULT NULL REFERENCES public.students(student_id) ON DELETE CASCADE,
    session_id_hash CHAR(64) NOT NULL
        CHECK (session_id_hash ~ '^[a-f0-9]{64}$'),
    created_at BIGINT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_ocr_upload_references_expiry
    ON public.ocr_upload_references(created_at);
CREATE INDEX IF NOT EXISTS idx_ocr_upload_references_owner
    ON public.ocr_upload_references(session_id_hash, student_id);

COMMIT;
