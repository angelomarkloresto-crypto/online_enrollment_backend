BEGIN;

ALTER TABLE public.sections
    ADD COLUMN IF NOT EXISTS semester VARCHAR(7);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'sections_semester_check'
          AND conrelid = 'public.sections'::regclass
    ) THEN
        ALTER TABLE public.sections
            ADD CONSTRAINT sections_semester_check
            CHECK (semester IS NULL OR semester IN ('1st sem', '2nd sem'));
    END IF;
END
$$;

COMMIT;
