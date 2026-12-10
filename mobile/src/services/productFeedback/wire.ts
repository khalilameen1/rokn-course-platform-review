import caseNumberPolicy from '../../config/contracts/support_case_number.json';
import {z} from 'zod';
import {firstBoolean} from '../api/responseDecoding';
import {
  isFeedbackPublicId,
  type FeedbackAttachment,
  type ProductFeedbackArtifact,
  type ProductFeedbackMessage,
  type ProductFeedbackCase,
} from './contracts';

type NativeUpload = {name: string; type: string; uri: string};

type NativeFormData = FormData & {
  append(name: string, value: string | NativeUpload): void;
};

export const createReplyBody = (input: {
  clientRequestId: string;
  message: string;
  attachment?: FeedbackAttachment;
}) => {
  const form = new FormData() as NativeFormData;
  form.append('client_request_id', input.clientRequestId);
  form.append('message', input.message.trim());
  if (input.attachment) {
    form.append('screenshot', {
      name: input.attachment.fileName || 'rokn-support.jpg',
      type: input.attachment.type || 'image/jpeg',
      uri: input.attachment.uri,
    });
  }
  return form;
};

const safeCaseNumber = (value: unknown, publicId: string) => {
  const candidate = String(value || '')
    .trim()
    .toUpperCase();
  return /^[0-9A-Z]{6,12}$/.test(candidate)
    ? candidate
    : publicId.slice(-caseNumberPolicy.suffix_length).toUpperCase();
};

const textField = z.string().trim().min(1);
const timestamp = textField.refine(value => Number.isFinite(Date.parse(value)));
const dimension = z.coerce.number().positive().optional().catch(undefined);
const artifact = z
  .object({
    id: z.union([z.number(), z.string()]).pipe(
      z.coerce
        .string<string | number>()
        .trim()
        .regex(/^(?:chatwoot-)?\d+$/),
    ),
    name: textField,
    mime: textField
      .toLowerCase()
      .refine(
        mime =>
          mime.startsWith('image/') || mime === 'application/octet-stream',
      ),
    url: textField.regex(/^https:\/\//i),
    expires_at: timestamp,
    width: dimension,
    height: dimension,
    size: z.coerce.number().nonnegative().catch(0),
  })
  .transform(
    ({expires_at, ...item}): ProductFeedbackArtifact => ({
      ...item,
      expiresAt: expires_at,
    }),
  );

function validItems<T>(schema: z.ZodType<T>, value: unknown): T[] {
  return Array.isArray(value)
    ? value.flatMap(item => {
        const parsed = schema.safeParse(item);
        return parsed.success ? [parsed.data] : [];
      })
    : [];
}

const parseArtifacts = (value: unknown) => validItems(artifact, value);
const messageSchema = z
  .object({
    public_id: textField,
    text: textField,
    created_at: timestamp,
    attachments: z.unknown().optional(),
    has_attachment: z.unknown().optional(),
    author: z.unknown().optional(),
  })
  .transform(
    (item): ProductFeedbackMessage => ({
      publicId: item.public_id,
      text: item.text,
      createdAt: item.created_at,
      attachments: parseArtifacts(item.attachments),
      hasAttachment: firstBoolean(item.has_attachment) ?? false,
      author: item.author === 'learner' ? 'learner' : 'support',
    }),
  );
const parseMessages = (value: unknown) => validItems(messageSchema, value);

const receiptSchema = z.looseObject({
  public_id: textField.refine(isFeedbackPublicId),
  created_at: timestamp,
});
const caseSchema = receiptSchema.extend({
  updated_at: timestamp,
  version: z.number().int().positive().optional().catch(undefined),
  message: textField,
  messages: z.array(z.unknown()),
});

export const parseCase = (input: unknown): ProductFeedbackCase => {
  const {data: value} = caseSchema.safeParse(input);
  if (!value) throw new Error('INVALID_SUPPORT_CASE');
  const {
    public_id: publicId,
    created_at: createdAt,
    updated_at: updatedAt,
    message,
  } = value;
  return {
    ...(value.support_replies_unavailable === true
      ? {supportRepliesUnavailable: true}
      : {}),
    attachments: parseArtifacts(value.attachments),
    caseNumber: safeCaseNumber(value.case_number, publicId),
    category: String(value.category || 'bug'),
    createdAt,
    message,
    messages: parseMessages(value.messages),
    publicId,
    status: String(value.status || 'in_progress'),
    updatedAt,
    version: value.version,
  };
};

const openReportsSchema = z.object({
  items: z.array(
    receiptSchema.extend({
      message: textField,
      case_number: z.unknown().optional(),
    }),
  ),
  pagination: z.object({
    next_before_id: z.number().int().positive().nullable(),
  }),
});

export const parseOpenReportPage = (input: unknown) => {
  const value = openReportsSchema.parse(input);
  return {
    items: value.items.map(item => ({
      caseNumber: safeCaseNumber(item.case_number, item.public_id),
      message: item.message,
      publicId: item.public_id,
    })),
    next: value.pagination.next_before_id,
  };
};
