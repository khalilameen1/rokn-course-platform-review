import {isApiRecord} from '../api/responseDecoding';

/** A server reset replaces every page that preceded it in the same read. */
export const keepPagesFromLastReset = <Page>(data: {
  pages: Page[];
  pageParams: unknown[];
}) => {
  const lastReset = data.pages.reduce(
    (found, page, index) =>
      index > 0 && isApiRecord(page) && page.page === 1 && page.reset === true
        ? index
        : found,
    0,
  );
  if (lastReset === 0) return data;
  return {
    pages: data.pages.slice(lastReset),
    pageParams: [{page: 1}, ...data.pageParams.slice(lastReset + 1)],
  };
};
