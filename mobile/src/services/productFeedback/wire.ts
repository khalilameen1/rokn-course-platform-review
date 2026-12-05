import {appBuildNumber} from '../../utils/appBuildNumber';
import screenKeyPolicy from '../../config/contracts/feedback_screen_key.json';
import caseNumberPolicy from '../../config/contracts/support_case_number.json';
import {z} from 'zod';
import {osMajor} from '../../utils/osMajor';
import {Dimensions, Platform} from 'react-native';
import appConfig from '../../../app.json';
import {firstBoolean} from '../api/responseDecoding';
import {
  backendCategory,
  isFeedbackPublicId,
  safeAccessToken,
  type FeedbackAttachment,
  type ProductFeedbackCategory,
  type ProductFeedbackContext,
  type ProductFeedbackArtifact,
  type ProductFeedbackMessage,
  type ProductFeedbackCase,
  type ProductFeedbackReceipt,
} from './contracts';

const invalidScreenCharacters = new RegExp(`[^${screenKeyPolicy.character_class}]+`, 'g');

const normalizeScreenKey = (value?: string) => {
  const normalized = String(value || 'feedback')
    .trim()
    .toLowerCase()
    .replace(invalidScreenCharacters, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, screenKeyPolicy.max_length);
  return normalized || 'feedback';
};

type NativeUpload = {name: string; type: string; uri: string};

type NativeFormData = FormData & {
  append(name: string, value: string | NativeUpload): void;
};

export const createFeedbackBody = ({
  attachment,
  category,
  context,
  message,
  clientRequestId,
}: {
  attachment?: FeedbackAttachment;
  category: ProductFeedbackCategory;
  context?: ProductFeedbackContext;
  message: string;
  clientRequestId: string;
}) => {
  const form = new FormData() as NativeFormData;
  form.append('client_request_id', clientRequestId);
  form.append('category', backendCategory[category]);
  form.append('message', message.trim());
  if (context?.includeDiagnostics) {
    const screen = Dimensions.get('window');
    form.append('platform', Platform.OS);
    form.append('app_version', appConfig.expo.version);
    form.append('screen_key', normalizeScreenKey(context.sourceScreen));
    form.append('locale', String(context.locale || 'ar').slice(0, 16));
    form.append(
      'screen_size',
      `${Math.round(screen.width)}x${Math.round(screen.height)}`,
    );
    form.append('font_scale', String(screen.fontScale || 1));
    const currentBuildNumber = appBuildNumber();
    if (currentBuildNumber) {
      form.append('build_number', String(currentBuildNumber));
    }
    const currentOsMajor = osMajor();
    if (currentOsMajor) {
      form.append('os_major', String(currentOsMajor));
    }
    form.append('device_tier', 'unknown');
    form.append('network_type', 'unknown');
  }
  if (attachment) {
    form.append('screenshot', {
      name: attachment.fileName || `rokn-feedback-${Date.now()}.jpg`,
      type: attachment.type || 'image/jpeg',
      uri: attachment.uri,
    });
  }
  return form;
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
    id: z
      .union([z.number(), z.string()])
      .pipe(z.coerce.string<string | number>().trim().regex(/^\d+$/)),
    name: textField,
    mime: textField.toLowerCase().startsWith('image/'),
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
  message: textField,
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
    ...(!Array.isArray(value.messages) ? {summaryOnly: true} : {}),
    attachments: parseArtifacts(value.attachments),
    caseNumber: safeCaseNumber(value.case_number, publicId),
    category: String(value.category || 'bug'),
    createdAt,
    message,
    messages: parseMessages(value.messages),
    publicId,
    status: String(value.status || 'in_progress'),
    updatedAt,
  };
};

export const parseReceipt = (
  payload: Record<string, unknown>,
): ProductFeedbackReceipt => {
  const {data} = receiptSchema.safeParse(payload);
  if (!data) throw new Error('INVALID_FEEDBACK_RECEIPT');
  const {public_id: publicId, created_at: createdAt} = data;
  return {
    accessToken: safeAccessToken(payload.access_token),
    attachments: parseArtifacts(payload.attachments),
    caseNumber: safeCaseNumber(payload.case_number, publicId),
    publicId,
    status: String(payload.status || 'new'),
    createdAt,
    replayed: firstBoolean(payload.replayed) ?? false,
    messages: parseMessages(payload.messages),
  };
};
