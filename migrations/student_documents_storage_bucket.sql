-- Ensure enrollment submissions have their required private Storage bucket.
-- Safe to rerun; an existing bucket keeps its current settings.
INSERT INTO storage.buckets (id, name, public, file_size_limit)
VALUES ('student-documents', 'student-documents', false, 10485760)
ON CONFLICT (id) DO NOTHING;
