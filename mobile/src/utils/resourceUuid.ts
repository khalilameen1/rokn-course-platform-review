import {z} from 'zod';

const uuid = z.uuid();

export const isResourceUuid = (
  value: unknown,
  maxVersion = 5,
): value is string =>
  typeof value === 'string' &&
  uuid.safeParse(value).success &&
  Number(value[14]) >= 1 &&
  Number(value[14]) <= maxVersion;
