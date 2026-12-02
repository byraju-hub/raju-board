// 빌드한 index.html 의 /_app/… 주소를 ./_app/… 로 바꾼다.
// 관리 화면은 # 주소를 써서 index.html 한 장만 있으므로, 상대 주소로 두면 게시판을 어느 폴더(/board, /news …)에 설치해도 그대로 동작한다.
import { readFileSync, writeFileSync } from 'node:fs';

const file = new URL('../../server/admin/index.html', import.meta.url);
const html = readFileSync(file, 'utf8');
const out = html.replace(/(["'(])\/(_app\/|favicon\.svg)/g, '$1./$2');
if (out === html) throw new Error('index.html 에서 바꿀 주소를 찾지 못했습니다.');
writeFileSync(file, out);
console.log('index.html: 상대 주소로 바꿈');
