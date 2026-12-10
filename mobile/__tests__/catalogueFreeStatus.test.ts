import {mapCatalogueCoursesPayload} from '../src/services/api/courseCatalogueContract';
import {courseCatalogueLabel} from '../src/components/view/courseCatalogueLabel';
import {cleanUnicodeText} from '../src/utils/unicodeText';

describe('catalogue free status', () => {
  it.each([
    {isFree: true, price: 0, label: 'مجاني'},
    {isFree: false, price: 150, label: 'مختار لك'},
    {isFree: false, price: null, label: 'مختار لك'},
    {isFree: false, price: 0, label: 'مختار لك'},
  ])(
    'uses server status for both cards when free=$isFree price=$price',
    ({isFree, price, label}) => {
      const [catalogue] = mapCatalogueCoursesPayload(
        [
          {
            id: 1,
            title: 'كورس',
            is_free: isFree,
            price,
            catalog_badge: {label: 'مختار لك'},
          },
        ],
        false,
      );
      const [search] = mapCatalogueCoursesPayload(
        [{course_id: 1, title: 'كورس', is_free: isFree, badge: 'مختار لك'}],
        true,
      );
      for (const course of [catalogue, search]) {
        expect(course.isFree).toBe(isFree);
        expect(cleanUnicodeText(courseCatalogueLabel(course))).toBe(label);
      }
    },
  );
});
