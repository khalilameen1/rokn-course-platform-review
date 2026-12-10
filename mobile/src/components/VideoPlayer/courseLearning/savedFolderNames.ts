import {cleanUnicodeText, truncateToCodePointLimit} from '../../../utils/unicodeText';

export const limitSavedFolderName = (value: string) =>
  truncateToCodePointLimit(value, 60);

/** Folder names compare as the server's normalized_name does. */
export const normalizedFolderName = (value: string) =>
  canonicalFolderName(value).toLocaleLowerCase('ar');

/** The default list one-tap save fills, like Instagram's "All posts". */
export const WATCH_LATER_FOLDER_NAME = 'المشاهدة لاحقًا';

export const EMPTY_WATCH_LATER_ID = 'empty-watch-later';

export const WATCH_LATER_LABEL = 'للمشاهدة لاحقًا';

export const isWatchLaterFolderName = (name: string) =>
  cleanUnicodeText(name, false) === WATCH_LATER_FOLDER_NAME;

export function canonicalFolderName(value: string) {
  const clean = cleanUnicodeText(value, false);
  return clean === WATCH_LATER_LABEL ? WATCH_LATER_FOLDER_NAME : clean;
}

export function findSavedFolder<T extends {name: string}>(folders: T[], name: string) {
  const target = normalizedFolderName(name);
  return folders.find(folder => cleanUnicodeText(folder.name, false).toLocaleLowerCase('ar') === target);
}

export function displayFolderName(name: string) {
  if (isWatchLaterFolderName(name)) return WATCH_LATER_LABEL;
  return name === WATCH_LATER_LABEL ? name + ' · قائمة شخصية' : name;
}

export function withCreatedFolder<T extends {id: string}>(folders: T[], created: T) {
  return [created, ...folders.filter(folder => folder.id !== created.id)];
}
