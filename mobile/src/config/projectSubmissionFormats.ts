import submissionTypes from './contracts/project_submission_types.json';

export const PROJECT_IMAGE_MIME_TYPES = submissionTypes.images.mime_types;
export const PROJECT_SUBMISSION_MIME_TYPES = Object.values(submissionTypes).flatMap(type => type.mime_types);

export const allowedFileTypesLabel = (mimeTypes: string[]) =>
  Object.values(submissionTypes)
    .filter(type => type.mime_types.some(mime => mimeTypes.includes(mime)) ||
      (type === submissionTypes.images && mimeTypes.some(mime => mime.startsWith('image/'))))
    .map(type => type.label)
    .join(' أو ');
