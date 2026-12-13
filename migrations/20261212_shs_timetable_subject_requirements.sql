ALTER TABLE public.timetable_settings
    ADD COLUMN IF NOT EXISTS term_weeks DECIMAL(4,1) DEFAULT NULL;

ALTER TABLE public.timetable_subjects
    ADD COLUMN IF NOT EXISTS curriculum_type VARCHAR(32) DEFAULT NULL;

ALTER TABLE public.timetable_subjects
    ADD COLUMN IF NOT EXISTS subject_type VARCHAR(32) DEFAULT NULL;

ALTER TABLE public.timetable_subjects
    ADD COLUMN IF NOT EXISTS duration_minutes INTEGER DEFAULT NULL;

ALTER TABLE public.timetable_subjects
    ADD COLUMN IF NOT EXISTS required_hours DECIMAL(6,2) DEFAULT NULL;
