import {sha256Hex} from '../../utils/sha256';
import {
  secureDeleteItem,
  secureGetItem,
  secureSetItem,
} from '../secureSessionStorage';

export const RECEIPTS_KEY = '@rokn/product-feedback-receipts/v1';
const vaultKey = (ownerKey: string) => 'rokn.feedback.' + sha256Hex(ownerKey);

export const readReceiptCredentials = async (
  ownerKey: string,
): Promise<Record<string, string>> => {
  const raw = await secureGetItem(vaultKey(ownerKey));
  return raw ? JSON.parse(raw) : {};
};

export const clearReceiptCredentials = (ownerKey: string) =>
  secureDeleteItem(vaultKey(ownerKey));

export const writeReceiptCredentials = (
  ownerKey: string,
  tokens: Record<string, string>,
) =>
  Object.keys(tokens).length
    ? secureSetItem(vaultKey(ownerKey), JSON.stringify(tokens))
    : clearReceiptCredentials(ownerKey);
