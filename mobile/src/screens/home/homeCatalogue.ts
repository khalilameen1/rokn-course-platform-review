import {normalizeText} from '../../utils/searchText';
import type {Course} from '../../types/Course';

export type HomeCourseSection = {
  id: string;
  title: string;
  data: Course[];
};

const byHomeOrder = (first: Course, second: Course) =>
  (first.homeSortOrder ?? 100) - (second.homeSortOrder ?? 100) ||
  first.title.localeCompare(second.title, 'ar') ||
  String(first.id).localeCompare(String(second.id), 'en', {numeric: true});

export const buildHomeSections = ({
  catalogue,
}: {
  catalogue: Course[];
}): HomeCourseSection[] => {
  const rowMap = new Map<
    string,
    {id: string; title: string; order: number; data: Course[]}
  >();

  catalogue.forEach(course => {
    course.homeRows?.forEach(row => {
      const current = rowMap.get(row.id) ?? {
        id: `classification-${row.id}`,
        title: row.title,
        order: row.order,
        data: [],
      };
      if (!current.data.some(item => item.id === course.id)) {
        current.data.push(course);
      }
      current.order = Math.min(current.order, row.order);
      rowMap.set(row.id, current);
    });
  });

  const configuredRows = [...rowMap.values()]
    .map(row => ({...row, data: row.data.sort(byHomeOrder)}))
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
  const [first, ...rest] = sections;
  const data = first.data.filter(course => !heroIds.has(String(course.id)));
  if (data.length === first.data.length) return sections;
  return data.length
    ? [{...first, data}, ...rest]
    : withoutHeroInFirstRail(rest, heroCourses);
};

export const selectHeroCourses = (catalogue: Course[]): Course[] =>
  catalogue.filter(
    course => course.published !== false && course.isMainCourse === true,
  ).slice(0, 1);

export type HomeSearchSuggestion = {label: string; classificationId?: string};

export const buildQuickSearches = (
  catalogue: Course[],
  defaults: string[],
): HomeSearchSuggestion[] => {
  const suggestions = new Map<string, HomeSearchSuggestion>();
  for (const course of catalogue) {
    for (const row of course.homeRows ?? []) {
      if (row.title && !suggestions.has(row.title)) {
        suggestions.set(row.title, {label: row.title, classificationId: row.id});
      }
    }
  }
  for (const label of defaults) {
    if (label && !suggestions.has(label)) suggestions.set(label, {label});
  }
  return [...suggestions.values()].slice(0, 6);
};

export const searchHomeCatalogue = ({
  catalogue,
  remoteCourses,
  searchQuery,
  loadedSearchQuery,
}: {
  catalogue: Course[];
  remoteCourses: Course[] | null;
  searchQuery: string;
  loadedSearchQuery: string;
}): Course[] => {
  const query = normalizeText(searchQuery);
  if (!query) return [];
  const resultQuery = normalizeText(loadedSearchQuery);
  const remoteBelongsToCurrentQuery =
    remoteCourses !== null && resultQuery === query;

  // A server search may match keywords and descriptions that are deliberately
  // absent from the compact card. Filtering that result again on the phone
  // creates false empty states. Once the response arrives, it is authoritative.
  if (remoteBelongsToCurrentQuery) {
    return Array.from(
      new Map(catalogue.map(course => [course.id, course])).values(),
    );
  }
  return [];
};
