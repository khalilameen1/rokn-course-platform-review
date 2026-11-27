import {fromByteArray} from 'base64-js';
import {sha256} from 'js-sha256';

export const sha256Hex = (value: string) => sha256(value);

export const sha256Base64Url = (value: string) =>
  fromByteArray(new Uint8Array(sha256.arrayBuffer(value)))
    .replace(/\+/g, '-')
    .replace(/\//g, '_')
    .split('=', 1)[0];
