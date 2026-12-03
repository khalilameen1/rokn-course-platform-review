import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import {useCourseRating} from '../src/screens/CourseDetails/details/useCourseRating';
import {deleteCourseRating, getCourseDetails, type CourseDetails} from '../src/services/roknApi';

jest.mock('../src/services/roknApi', () => ({
  deleteCourseRating: jest.fn(),
  getCourseDetails: jest.fn(),
}));

it('recovers a committed deletion for a former subscriber without deleting again', async () => {
  const initial = {id: '7', userRating: 4, ratingVersion: 5, ratingEligible: false} as CourseDetails;
  const confirmed = {...initial, userRating: null, ratingVersion: 6, ratingsCount: 0, ratingAverage: null};
  jest.mocked(deleteCourseRating).mockRejectedValueOnce(new Error('Network Error'));
  jest.mocked(getCourseDetails).mockResolvedValueOnce(confirmed);
  const reload = jest.fn();
  const setNotice = jest.fn();
  let remove!: () => Promise<void>;
  let current: CourseDetails | null = initial;
  function Harness() {
    const [course, setCourse] = React.useState<CourseDetails | null>(initial);
    current = course;
    remove = useCourseRating({
      course, courseId: '7', identityKey: 'student', owned: false,
      reload, serverSession: true, setCourse, setNotice,
    }).remove;
    return null;
  }
  let view!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    view = TestRenderer.create(<Harness />);
  });
  try {
    await act(async () => { await remove(); });
    expect(current).toEqual(expect.objectContaining({userRating: null, ratingVersion: 6}));
    expect(deleteCourseRating).toHaveBeenCalledTimes(1);
    expect(setNotice).toHaveBeenCalledTimes(1);
    expect(setNotice).toHaveBeenCalledWith('');
    expect(reload).not.toHaveBeenCalled();
  } finally {
    act(() => view.unmount());
  }
});
