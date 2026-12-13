BEGIN;

ALTER TABLE public.sections
    ADD COLUMN IF NOT EXISTS enrollment_period_id BIGINT DEFAULT NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_constraint
        WHERE conname = 'fk_sections_enrollment_period'
          AND conrelid = 'public.sections'::regclass
    ) THEN
        ALTER TABLE public.sections
            ADD CONSTRAINT fk_sections_enrollment_period
            FOREIGN KEY (enrollment_period_id)
            REFERENCES public.enrollment_periods(enrollment_period_id)
            ON DELETE RESTRICT
            ON UPDATE CASCADE;
    END IF;
END
$$;

DO $$
DECLARE
    duplicate_count INTEGER;
BEGIN
    SELECT COUNT(*)
      INTO duplicate_count
      FROM (
          SELECT 1
          FROM public.sections
          GROUP BY
              LOWER(BTRIM(section_name)),
              grade_level,
              COALESCE(semester, ''),
              COALESCE(enrollment_period_id, 0)
          HAVING COUNT(*) > 1
      ) duplicate_groups;

    IF duplicate_count > 0 THEN
        RAISE EXCEPTION
            'Section name uniqueness migration blocked by % existing duplicate group(s). '
            'Resolve them with a reviewed mapping before retrying.',
            duplicate_count;
    END IF;
END
$$;

CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_name_grade_semester_period
    ON public.sections (
        LOWER(BTRIM(section_name)),
        grade_level,
        COALESCE(semester, ''),
        COALESCE(enrollment_period_id, 0)
    );

CREATE INDEX IF NOT EXISTS idx_sections_enrollment_period
    ON public.sections (enrollment_period_id);

-- Existing rows with a NULL enrollment_period_id are intentionally left NULL.
-- Do not infer or assign a period automatically. If a reviewed school-year
-- mapping is available, update only the affected rows before creating
-- period-specific sections.

COMMIT;
