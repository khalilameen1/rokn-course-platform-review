import {Subject} from 'rxjs';

const unavailableCourses = new Subject<string>();

export const subscribeToUnavailableCourses = (listener: (courseId: string) => void) => {
  const subscription = unavailableCourses.subscribe(listener);
  return () => subscription.unsubscribe();
};

export const publishUnavailableCourse = (courseId: string) => unavailableCourses.next(courseId);
