import {sha256Hex} from '../../utils/sha256';
import {secureDeleteItem} from '../secureSessionStorage';

// Cleared at logout for installations that formerly stored guest case tokens.
export const RECEIPTS_KEY = '@rokn/product-feedback-receipts/v1';
const vaultKey = (ownerKey: string) => 'rokn.feedback.' + sha256Hex(ownerKey);

export const clearReceiptCredentials = (ownerKey: string) =>
  secureDeleteItem(vaultKey(ownerKey));
