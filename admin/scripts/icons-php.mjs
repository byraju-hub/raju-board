// 방문자 화면(PHP)에 쓰는 Lucide 아이콘을 server/lib/icons.php 로 만든다. 아이콘을 더하면 아래 목록에 넣고 다시 실행:
//   node scripts/icons-php.mjs
import { readFileSync, writeFileSync } from 'node:fs';

import { readFileSync as read } from 'node:fs';
const BOARD_ICONS = JSON.parse(read(new URL('../src/lib/board-icons.json', import.meta.url), 'utf8')).map((r) => r[0]);
const BASE = [
	'search', 'pin', 'paperclip', 'download', 'chevron-left', 'chevron-right', 'chevron-up', 'chevron-down', 'arrow-left',
	'list', 'pen-line', 'pencil', 'log-in', 'log-out', 'play', 'lock', 'file-text', 'images', 'square-play', 'folder-open',
	'triangle-alert', 'eye', 'circle-user-round', 'settings'
];
const NAMES = [...new Set([...BASE, ...BOARD_ICONS])];
const dir = new URL('../node_modules/lucide-static/icons/', import.meta.url);
const pkg = JSON.parse(readFileSync(new URL('../node_modules/lucide-static/package.json', import.meta.url), 'utf8'));
const license = readFileSync(new URL('../node_modules/lucide-static/LICENSE', import.meta.url), 'utf8').trim();
const rows = NAMES.map((n) => {
	const svg = readFileSync(new URL(n + '.svg', dir), 'utf8');
	const inner = svg.replace(/^[\s\S]*?<svg[^>]*>/, '').replace(/<\/svg>[\s\S]*$/, '').replace(/\s*\n\s*/g, '').trim();
	return `    '${n}' => '${inner.replace(/'/g, "\'")}',`;
});
const php = `<?php
declare(strict_types=1);

namespace RajuBoard;

// Lucide 아이콘 ${pkg.version} (https://lucide.dev) 중 방문자 화면에 쓰는 것만. admin/scripts/icons-php.mjs 로 만든다 (직접 고치지 말 것).
/*
${license.replace(/\*\//g, '* /')}
*/

const RB_ICONS = [
${rows.join('\n')}
];

/** 선 아이콘 svg. 크기·색은 CSS(.rb-icon)가 정한다. */
function icon(string $name, string $class = ''): string
{
    $inner = RB_ICONS[$name] ?? '';
    return '<svg class="rb-icon' . ($class !== '' ? ' ' . $class : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false">' . $inner . '</svg>';
}
`;
writeFileSync(new URL('../../server/lib/icons.php', import.meta.url), php);
console.log(`server/lib/icons.php: ${NAMES.length}개`);
