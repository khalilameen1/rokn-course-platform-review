import fs from 'node:fs/promises';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import openapiTS, {astToString} from 'openapi-typescript';
import prettier from 'prettier';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const schema = new URL(
  '../../backend/resources/api/course-wire.openapi.json',
  import.meta.url,
);
const output = path.join(root, 'src/services/api/generated/courseWire.ts');
const source = astToString(await openapiTS(schema));
const formatted = await prettier.format(source, {
  ...(await prettier.resolveConfig(output)),
  filepath: output,
});

if (process.argv.includes('--check')) {
  const current = await fs.readFile(output, 'utf8');
  if (current.replace(/\r\n/g, '\n') !== formatted.replace(/\r\n/g, '\n')) {
    throw new Error('Course response types changed. Run npm run api:generate.');
  }
} else {
  await fs.mkdir(path.dirname(output), {recursive: true});
  await fs.writeFile(output, formatted);
}
