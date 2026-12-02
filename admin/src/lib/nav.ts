// 화면 안의 주소. 관리 화면은 # 뒤에 주소를 둔다: href('/p/12') → '#/p/12'
import { resolve } from '$app/paths';
import { goto } from '$app/navigation';

const r = resolve as unknown as (p: string) => string;

export const href = (p: string): string => r(p);
export const go = (p: string, replace = false) => goto(r(p), { replaceState: replace });
