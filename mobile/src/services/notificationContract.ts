import {z} from 'zod';
import {parseRoknDestination} from '../navigation/deepLinks';
import {notificationKinds} from './notificationCampaigns';

const text = z.string().refine(value => value.trim().length > 0);
export const notificationIdentity = z.object({
  id: z.string().regex(/^\d+$/),
  title: text,
  createdAt: z.string().refine(value => Number.isFinite(Date.parse(value))),
  read: z.boolean(),
});

export const notificationContract = notificationIdentity
  .extend({
    campaignId: z.string().optional(),
    type: z.string(),
    description: text,
    link: z
      .string()
      .refine(value => Boolean(parseRoknDestination(value)))
      .optional(),
    courseId: z.string().optional(),
    imageUrl: z.string().optional(),
    homeCourse: z
      .object({id: z.string(), title: z.string(), imageUrl: z.string()})
      .optional(),
    actionLabel: z.string(),
    kind: z.enum(notificationKinds),
    tone: z.enum(['learning', 'project', 'coins']),
  })
  .refine(item => Boolean(item.link) === Boolean(item.actionLabel.trim()));

export type Notification = z.infer<typeof notificationContract>;
