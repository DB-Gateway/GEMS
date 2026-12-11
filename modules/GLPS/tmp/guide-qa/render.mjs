import fs from 'node:fs/promises';
import { FileBlob, SpreadsheetFile } from '@oai/artifact-tool';

const workbook = await SpreadsheetFile.importXlsx(await FileBlob.load('../guide-qa.xlsx'));
console.log((await workbook.inspect({kind: 'sheet', include: 'id,name', maxChars: 1500})).ndjson);
for (const [name, sheetName, range] of [
  ['branch-guide', 'Branch - Guide', 'A1:C15'],
  ['vehicle-guide', 'Vehicle - Guide', 'A1:E14'],
  ['vehicle-fuso', 'Vehicle - Guide', 'A112:E118'],
  ['vehicle-icar', 'Vehicle - Guide', 'A251:E252'],
]) {
  const preview = await workbook.render({sheetName, range, scale: 1.5, format: 'png'});
  await fs.writeFile(`${name}.png`, new Uint8Array(await preview.arrayBuffer()));
  console.log(JSON.stringify({name, range, output: `${name}.png`}));
}
