// Docasna kontrola: skontroluje syntax vsetkych inline <script> blokov v HTML subore.
const fs = require('fs');
const file = process.argv[2];
const html = fs.readFileSync(file, 'utf8');
const re = /<script\b([^>]*)>([\s\S]*?)<\/script>/gi;
let m, i = 0, bad = 0;
while ((m = re.exec(html)) !== null) {
  const attrs = m[1] || '';
  if (/\bsrc\s*=/.test(attrs)) continue;
  i++;
  const code = m[2];
  try {
    new Function(code);
  } catch (e) {
    bad++;
    const line = html.slice(0, m.index).split('\n').length;
    console.log('CHYBA v script bloku #' + i + ' (zacina na riadku ' + line + '): ' + e.message);
  }
}
console.log(bad === 0 ? ('OK: ' + i + ' inline script blokov bez chyby') : ('CHYBY: ' + bad));
process.exit(bad === 0 ? 0 : 1);
