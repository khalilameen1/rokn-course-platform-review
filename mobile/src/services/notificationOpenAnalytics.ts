import type {RoknDestination} from '../navigation/deepLinks';
import {trackProductEvent} from './productAnalytics';

export function trackNotificationOpen(
  campaignId: string | undefined,
  origin: 'home' | 'notification',
  destination?: RoknDestination | null,
) {
  if (!campaignId && origin !== 'home') return;
  const course = destination?.name === 'Reels' || destination?.name === 'CourseDetails'
    ? destination
    : undefined;
  const context = {
    source: 'notification' as const,
    campaign_key: campaignId,
    course_id: course?.params.courseId,
  };
  void trackProductEvent({...context, event_name: 'notification_opened', screen_key: origin});
  if (course) {
    void trackProductEvent({
      ...context,
      event_name: 'course_opened',
      screen_key: course.name === 'Reels' ? 'player' : 'course_details',
    });
  }
}
