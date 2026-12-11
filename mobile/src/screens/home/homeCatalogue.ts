import uniqBy from 'lodash/uniqBy';
import type {SearchEntry} from '../../services/searchHistory';
import type {Course} from '../../types/Course';

export type HomeCourseSection = {
  id: string;
  classificationId: string;
  title: string;
  data: Course[];
};

const byHomeOrder = (first: Course, second: Course) =>
  (first.homeSortOrder ?? 100) - (second.homeSortOrder ?? 100) ||
  first.title.localeCompare(second.title, 'ar') ||
  String(first.id).localeCompare(String(second.id), 'en', {numeric: true});

export const buildHomeSections = ({
  catalogue,
  directory,
}: {
  catalogue: Course[];
  directory?: Course['homeRows'];
}): HomeCourseSection[] => {
  const rowMap = new Map<string, HomeCourseSection & {order: number}>();
  const rows = directory ?? catalogue.flatMap(course => course.homeRows ?? []);
  for (const row of rows) {
    rowMap.set(row.id, {
      id: `classification-${row.id}`,
      classificationId: row.id,
      title: row.title,
      order: row.order,
      data: [],
    });
  }

  catalogue.forEach(course => {
    course.homeRows?.forEach(row => {
      rowMap.get(row.id)?.data.push(course);
    });
  });

  const configuredRows = [...rowMap.values()]
    .map(row => ({...row, data: uniqBy(row.data, 'id').sort(byHomeOrder)}))
    .sort(
      (first, second) =>
        first.order - second.order ||
        first.title.localeCompare(second.title, 'ar'),
    );

  return configuredRows;
};

/**
 * The hero already presents its course above the fold. Repeating it as a card
 * in the first rail shows the same course twice on the first screen, so the
 * first rail skips it (later rails, below the fold, keep their full list).
 */
export const withoutHeroInFirstRail = (
  sections: HomeCourseSection[],
  heroCourses: Course[],
): HomeCourseSection[] => {
  if (!heroCourses.length || !sections.length) return sections;
  const heroIds = new Set(heroCourses.map(course => String(course.id)));
  let result = sections;
  for (const [index, section] of sections.entries()) {
    const data = section.data.filter(course => !heroIds.has(String(course.id)));
    if (data.length !== section.data.length) {
      if (result === sections) result = [...sections];
      result[index] = {...section, data};
    }
    if (data.length) break;
  }
  return result;
};

export const selectHeroCourses = (catalogue: Course[]): Course[] =>
  catalogue
    .filter(
      course => course.published !== false && course.isMainCourse === true,
    )
    .slice(0, 1);

export const buildQuickSearches = (
  sections: HomeCourseSection[],
): SearchEntry[] => {
  const suggestions = new Map<string, SearchEntry>();
  for (const row of sections) {
    if (!suggestions.has(row.title)) {
      suggestions.set(row.title, {
        label: row.title,
        classificationId: row.classificationId,
      });
    }
  }
  return [...suggestions.values()].slice(0, 6);
};
