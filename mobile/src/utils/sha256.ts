import {base64urlnopad} from '@scure/base';
import {sha256} from 'js-sha256';

export const sha256Hex = (value: string) => sha256(value);

export const sha256Base64Url = (value: string) =>
  base64urlnopad.encode(new Uint8Array(sha256.arrayBuffer(value)));
