export const isFinalNativeCheckoutStatus = (status: string) =>
  ['completed', 'cancelled', 'expired', 'reconfirm_required'].includes(status);
