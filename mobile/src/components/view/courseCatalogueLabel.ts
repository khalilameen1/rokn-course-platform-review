import {formatArabicDisplayText} from '../../constants/arabicFormatting';
import type {Course} from '../../types/Course';

/** Discovery cards show one public label, never the learner's progress. */
export const courseCatalogueLabel = (
  course: Pick<Course, 'published' | 'isFree' | 'label'>,
  sectionTitle?: string,
): string => {
  const label = formatArabicDisplayText(
    course.published === false
      ? 'قريبًا'
      : course.isFree === true
      ? 'مجاني'
      : course.label,
  );
  return label === formatArabicDisplayText(sectionTitle) ? '' : label;
};
