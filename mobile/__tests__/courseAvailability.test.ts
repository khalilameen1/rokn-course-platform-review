import {
  publishUnavailableCourse,
  subscribeToUnavailableCourses,
} from '../src/services/api/courseAvailability';

it('delivers course removal only to the screens still subscribed', () => {
  const closedScreen = jest.fn();
  const catalogue = jest.fn();
  const close = subscribeToUnavailableCourses(closedScreen);
  const unmount = subscribeToUnavailableCourses(catalogue);
  try {
    publishUnavailableCourse('12');
    close();
    publishUnavailableCourse('19');
    expect(closedScreen.mock.calls).toEqual([['12']]);
    expect(catalogue.mock.calls).toEqual([['12'], ['19']]);
  } finally {
    close();
    unmount();
  }
});
