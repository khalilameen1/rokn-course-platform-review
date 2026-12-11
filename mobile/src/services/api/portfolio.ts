import portfolioOrder from '../../config/contracts/portfolio_order.json';
import {isPortfolioVideo, MAX_PORTFOLIO_BATCH_COUNT} from '../portfolioMediaPolicy';
import {publicRequest} from '../../constants/api';
import {subscriptionMessages} from '../../constants/subscriptionMessages';
import {
  assertAccountSessionBoundary,
  captureAccountSessionBoundary,
  type AccountSessionBoundary,
} from '../accountStorage';
import {uploadPortfolioVideo} from '../portfolioVideoUpload';
import type {PortfolioTransferObserver} from '../portfolioUploadProgress';
import {assertPortfolioTransferActive} from '../portfolioTransferControl';
import {withUploadStallTimeout} from '../uploadStallTimeout';
import {
  isApiRecord,
  isResourceListPayload,
  payload,
  resourceList,
  responseEnvelope,
} from './responseDecoding';
import {
  type EligibleProject,
  type EligibleProjectDto,
  isValidPortfolioList,
  mapPortfolioItem,
  mapPortfolioMedia,
  mapPortfolioMutation,
  mapPortfolioProfile,
  normalizePortfolioChips,
  PORTFOLIO_PAGE_SIZE,
  PORTFOLIO_SKILLS_MAX,
  PORTFOLIO_TOOLS_MAX,
  type PortfolioItem,
  type PortfolioItemDto,
  type PortfolioMedia,
  type PortfolioProfile,
  type PortfolioUpload,
} from './portfolioContract';

export type {
  EligibleProject,
  PortfolioItem,
  PortfolioMedia,
  PortfolioProfile,
  PortfolioUpload,
} from './portfolioContract';

/** A fresh server decision, never an offline entitlement or a tier-name guess. */
export const assertPortfolioUploadAccess = async (
  boundary: AccountSessionBoundary,
  signal?: AbortSignal,
): Promise<void> => {
  assertAccountSessionBoundary(boundary);
  assertPortfolioTransferActive(signal);
  const data = payload<unknown>(
    await (signal
      ? publicRequest.get('portfolio/upload-access', {signal})
      : publicRequest.get('portfolio/upload-access')),
  );
  assertAccountSessionBoundary(boundary);
  if (!isApiRecord(data) || typeof data.can_upload !== 'boolean') {
    throw new Error('PORTFOLIO_UPLOAD_ACCESS_CONTRACT_INVALID');
  }
  if (!data.can_upload) {
    throw {
      status: 403,
      data: {
        code: 'PORTFOLIO_CERTIFICATE_SUBSCRIPTION_REQUIRED',
        has_subscription: data.has_subscription === true,
        message:
          data.has_subscription === true
            ? subscriptionMessages.portfolioUpgrade.body
            : subscriptionMessages.portfolioSubscribe.body,
      },
    };
  }
};

export const getPortfolioProfile = async (
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioProfile> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  const data = payload<unknown>(await publicRequest.get('portfolio-profile'));
  assertAccountSessionBoundary(boundary);
  return mapPortfolioProfile(data);
};

/** Only fields present in the patch are sent (PortfolioProfileController). */
export type PortfolioProfilePatch = {
  headline?: string;
  skills?: string[];
};

export const updatePortfolioProfile = async (
  patch: PortfolioProfilePatch,
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioProfile> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const body: Record<string, unknown> = {};
  if (patch.headline !== undefined) body.portfolio_headline = patch.headline;
  if (patch.skills !== undefined) {
    body.portfolio_skills = normalizePortfolioChips(
      patch.skills,
      PORTFOLIO_SKILLS_MAX,
    );
  }
  const data = payload<unknown>(
    await publicRequest.put('portfolio-profile', body),
  );
  assertAccountSessionBoundary(boundary);
  return mapPortfolioProfile(data, {headline: patch.headline});
};

export type PortfolioPage<Item = PortfolioItem> = {
  items: Item[];
  nextCursor: string | null;
  liveProjectCount: number;
};

export const getPortfolioPage = async (
  boundary: AccountSessionBoundary,
  cursor: string | null,
  signal?: AbortSignal,
): Promise<PortfolioPage> => {
  assertAccountSessionBoundary(boundary);
  const response = await publicRequest.get('portfolio', {
    signal,
    params: {
      summary: 1,
      pagination_mode: 'cursor',
      per_page: PORTFOLIO_PAGE_SIZE,
      ...(cursor ? {cursor} : {}),
    },
  });
  assertAccountSessionBoundary(boundary);
  const data = payload(response);
  if (!isResourceListPayload(data)) {
    throw new Error('PORTFOLIO_LIST_CONTRACT_INVALID');
  }
  const items = resourceList<PortfolioItemDto>(data);
  const {pagination} = responseEnvelope(response);
  if (
    !isValidPortfolioList(items) ||
    items.length > PORTFOLIO_PAGE_SIZE ||
    !isApiRecord(pagination) ||
    typeof pagination.has_more_pages !== 'boolean' ||
    typeof pagination.live_project_count !== 'number' ||
    !Number.isSafeInteger(pagination.live_project_count) ||
    pagination.live_project_count < 0
  ) {
    throw new Error('PORTFOLIO_LIST_CONTRACT_INVALID');
  }
  const nextCursor = pagination.has_more_pages ? pagination.next_cursor : null;
  if (
    pagination.has_more_pages &&
    (typeof nextCursor !== 'string' || !nextCursor || nextCursor === cursor)
  ) {
    throw new Error('PORTFOLIO_LIST_CONTRACT_INVALID');
  }
  return {
    items: items.map(item => mapPortfolioItem(item)),
    nextCursor: typeof nextCursor === 'string' ? nextCursor : null,
    liveProjectCount: pagination.live_project_count,
  };
};

export const getPortfolioItem = async (
  id: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioItem> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload(await publicRequest.get(`portfolio/${id}`));
  assertAccountSessionBoundary(boundary);
  return mapPortfolioMutation(data, id);
};

export const createPortfolioItem = async (
  input: {
    title: string;
    summary: string;
    sourceProjectId?: string;
    courseId?: string;
    clientRequestId: string;
    expectedMediaCount: number;
  },
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioItem> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload(
    await publicRequest.post(
      'portfolio',
      {
        client_request_id: input.clientRequestId,
        title: input.title,
        description: input.summary,
        expected_media_count: Math.max(
          0,
          Math.min(MAX_PORTFOLIO_BATCH_COUNT, input.expectedMediaCount),
        ),
        ...(input.sourceProjectId
          ? {source_project_id: input.sourceProjectId}
          : {}),
        ...(input.courseId ? {course_id: input.courseId} : {}),
      },
      {headers: {'Idempotency-Key': input.clientRequestId}},
    ),
  );
  assertAccountSessionBoundary(boundary);
  return mapPortfolioMutation(data);
};

export const finalizePortfolioItem = async (
  id: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioItem> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload(await publicRequest.post(`portfolio/${id}/finalize`, {publish: true}));
  assertAccountSessionBoundary(boundary);
  return mapPortfolioMutation(data, id);
};

/**
 * Partial project update (POST portfolio/{id}). Only present keys are sent,
 * so a hide/show or reorder never rewrites the text fields.
 */
export type PortfolioItemPatch = {
  title?: string;
  summary?: string;
  role?: string;
  tools?: string[];
  externalUrl?: string;
  /** false hides the project from the public link without deleting it. */
  visible?: boolean;
  /** An image media id of this project; null returns to the first image. */
  coverMediaId?: string | null;
  featured?: boolean;
  sortOrder?: number;
};

export const portfolioItemPatchBody = (input: PortfolioItemPatch) => {
  const body: Record<string, unknown> = {};
  if (input.title !== undefined) body.title = input.title;
  if (input.summary !== undefined) body.description = input.summary;
  if (input.role !== undefined) body.role = input.role;
  if (input.tools !== undefined)
    body.tools = normalizePortfolioChips(input.tools, PORTFOLIO_TOOLS_MAX);
  if (input.externalUrl !== undefined)
    body.external_url = input.externalUrl.trim() || null;
  if (input.visible !== undefined) body.is_public = input.visible;
  if (input.coverMediaId !== undefined)
    body.cover_media_id =
      input.coverMediaId === null ? null : Number(input.coverMediaId);
  if (input.featured !== undefined) body.is_featured = input.featured;
  if (input.sortOrder !== undefined)
    body.sort_order = Math.max(0, Math.min(portfolioOrder.max_position, Math.round(input.sortOrder)));
  return body;
};

export const movePortfolioItem = async (
  id: string,
  neighborId: string,
  direction: -1 | 1,
  boundary: AccountSessionBoundary,
): Promise<void> => {
  assertAccountSessionBoundary(boundary);
  await publicRequest.post(`portfolio/${id}/move`, {neighbor_id: Number(neighborId), direction});
  assertAccountSessionBoundary(boundary);
};

export const updatePortfolioItem = async (
  id: string,
  input: PortfolioItemPatch,
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioItem> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload(
    await publicRequest.post(`portfolio/${id}`, portfolioItemPatchBody(input)),
  );
  assertAccountSessionBoundary(boundary);
  return mapPortfolioMutation(data, id);
};

export const appendPortfolioMedia = async (
  id: string,
  file: PortfolioUpload,
  clientRequestId: string,
  ownerBoundary?: AccountSessionBoundary,
  onProgress?: PortfolioTransferObserver,
  signal?: AbortSignal,
): Promise<PortfolioMedia> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  // Also covers durable queue replay before sending image bytes or resuming video.
  await assertPortfolioUploadAccess(boundary, signal);
  assertPortfolioTransferActive(signal);
  if (isPortfolioVideo(file.type)) {
    const direct = await uploadPortfolioVideo(
      id,
      file,
      clientRequestId,
      boundary,
      onProgress,
      signal,
    );
    assertAccountSessionBoundary(boundary);
      const item = mapPortfolioMedia([direct])[0];
    if (!item) throw new Error('PORTFOLIO_MEDIA_CONTRACT_INVALID');
    return item;
  }
  const form = new FormData();
  form.append('client_request_id', clientRequestId);
  form.append('file_type', 'image');
  form.append('file', {
    uri: file.uri,
    type: file.type || 'image/jpeg',
    name: file.fileName || `portfolio-${Date.now()}.jpg`,
  } as unknown as Blob);
  let active = true;
  assertAccountSessionBoundary(boundary);
  assertPortfolioTransferActive(signal);
  try {
    onProgress?.({loaded: 0, total: null, phase: 'uploading'});
  } catch {
    // Presentation cannot fail delivery.
  }
  let response;
  try {
    // A stall timeout, not a 60 s total: a moving slow upload must finish.
    response = await withUploadStallTimeout(
      transport =>
        publicRequest.post(`portfolio/${id}/media`, form, {
          ...transport,
          headers: {'Idempotency-Key': clientRequestId},
        }),
      {
        signal,
        onUploadProgress: event => {
          if (
            signal?.aborted ||
            !active ||
            !onProgress ||
            !Number.isFinite(event.loaded) ||
            event.loaded < 0
          )
            return;
          const total =
            typeof event.total === 'number' &&
            Number.isFinite(event.total) &&
            event.total > 0
              ? event.total
              : null;
          try {
            assertAccountSessionBoundary(boundary);
            onProgress({
              loaded: event.loaded,
              total,
              phase: total && event.loaded >= total ? 'saving' : 'uploading',
            });
          } catch {
            /* Progress is presentation, not a mutation result. */
          }
        },
      },
    );
  } finally {
    active = false;
  }
  const data = payload(response);
  assertAccountSessionBoundary(boundary);
  const item = mapPortfolioMedia([data])[0];
  if (!item) throw new Error('PORTFOLIO_MEDIA_CONTRACT_INVALID');
  return item;
};

const alreadyDeleted = (error: unknown) => {
  const failure = error as {status?: unknown; response?: {status?: unknown}};
  return Number(failure.status ?? failure.response?.status ?? 0) === 404;
};

export const deletePortfolioMedia = async (
  portfolioId: string,
  mediaId: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<PortfolioItem | null> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  let receipt: unknown;
  try {
    receipt = payload(
      await publicRequest.delete(`portfolio/${portfolioId}/media/${mediaId}`),
    );
  } catch (error) {
    assertAccountSessionBoundary(boundary);
    if (!alreadyDeleted(error)) throw error;
  }
  assertAccountSessionBoundary(boundary);
  if (
    isApiRecord(receipt) &&
    Object.prototype.hasOwnProperty.call(receipt, 'item')
  ) {
    return receipt.item === null
      ? null
      : mapPortfolioMutation(receipt.item, portfolioId);
  }

  // Older servers acknowledge the deletion without sending the current project.
  try {
    return await getPortfolioItem(portfolioId, boundary);
  } catch (error) {
    assertAccountSessionBoundary(boundary);
    if (!alreadyDeleted(error)) throw error;
    return null;
  }
};

export const getEligibleProjectPage = async (
  ownerBoundary?: AccountSessionBoundary,
  {page = 1, sourceProjectId, signal}: {page?: number; sourceProjectId?: string; signal?: AbortSignal} = {},
): Promise<{items: EligibleProject[]; nextPage: number | null}> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  const data = payload(
    await publicRequest.get('portfolio/eligible-projects', {
      signal,
      params: sourceProjectId
        ? {source_project_id: sourceProjectId}
        : {page, per_page: 50, simple: 1},
    }),
  );
  assertAccountSessionBoundary(boundary);
  if (!isApiRecord(data) || !isResourceListPayload(data.items)) {
    throw new Error('PORTFOLIO_ELIGIBLE_PROJECTS_CONTRACT_INVALID');
  }
  const items = resourceList<EligibleProjectDto>(data.items);
  if (
    items.some(
      item => !isApiRecord(item) || !item.project_id || !item.course?.id,
    )
  ) {
    throw new Error('PORTFOLIO_ELIGIBLE_PROJECTS_CONTRACT_INVALID');
  }
  // Earlier backends ignore the optional lookup. Only trust a canonical
  // replacement project when the server confirms the lookup was applied.
  const matchingItems =
    sourceProjectId && String(data.source_project_id ?? '') !== sourceProjectId
      ? items.filter(item => String(item.project_id) === sourceProjectId)
      : items;
  let nextPage: number | null = null;
  if (!sourceProjectId) {
    const pagination = data.pagination;
    if (!isApiRecord(pagination) || pagination.current_page !== page) {
      throw new Error('PORTFOLIO_ELIGIBLE_PROJECTS_CONTRACT_INVALID');
    }
    if (typeof pagination.has_more === 'boolean') {
      nextPage = pagination.has_more ? page + 1 : null;
    } else {
      const last = pagination.last_page;
      if (typeof last !== 'number' || !Number.isSafeInteger(last) || last < 1) {
        throw new Error('PORTFOLIO_ELIGIBLE_PROJECTS_CONTRACT_INVALID');
      }
      nextPage = page < last ? page + 1 : null;
    }
  }
  const projects = matchingItems.map(item => {
    const course = item.course!;
    return {
      projectId: String(item.project_id),
      courseId: String(course.id),
      title: String(item.title || 'مشروع تطبيقي'),
      summary: String(item.requirements || ''),
      courseName: String(course.title || course.title_en || 'كورس ركن'),
      courseImage: course.image ? String(course.image) : undefined,
      moduleName: item.module?.title ? String(item.module.title) : undefined,
      passedAt: item.passed_at ? String(item.passed_at) : undefined,
    };
  });
  return {items: projects, nextPage};
};

export const deletePortfolioItem = async (
  id: string,
  ownerBoundary?: AccountSessionBoundary,
): Promise<void> => {
  const boundary = ownerBoundary || (await captureAccountSessionBoundary());
  assertAccountSessionBoundary(boundary);
  try {
    await publicRequest.delete(`portfolio/${id}`);
    assertAccountSessionBoundary(boundary);
  } catch (error) {
    assertAccountSessionBoundary(boundary);
    if (!alreadyDeleted(error)) throw error;
  }
};
