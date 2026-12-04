<script lang="ts">
	// 설정 (관리자): 사이트 이름, 포인트 색, 글꼴, 저장 공간, 사진 크기, 휴지통, 첨부 형식
	import { onMount } from 'svelte';
	import { Settings2, Palette, HardDrive, Image, Save, Pin, PenLine, RotateCcw, Type as TypeIcon } from '@lucide/svelte';
	import { api, errMsg, applyAccent, applyFont, loadFontCss } from '#lib/api.svelte.ts';
	import { toast } from '#lib/toast.svelte.ts';
	import { size } from '#lib/fmt.ts';
	import type { Accent, FontOption, FontUse, Settings } from '#lib/types.ts';

	const DEFAULT = '#2f4a8a';
	const SAMPLE = '성탄 예배 안내와 12월 행사 사진';

	let s = $state<Settings | null>(null);
	let exts = $state('');
	let color = $state('');
	let font = $state('');
	let error = $state('');
	let saving = $state(false);

	onMount(async () => {
		try {
			s = await api.get<Settings>('/settings');
			exts = s.file_exts.join(', ');
			color = s.accent_color;
			font = s.font;
			s.fonts.forEach(preview);
		} catch (e) {
			error = errMsg(e);
		}
	});

	const valid = $derived(color === '' || /^#[0-9a-fA-F]{6}$/.test(color));
	const shown = $derived(valid && color ? color : DEFAULT);

	/** 흰 글자가 4.5:1 을 넘는지 (미리보기의 버튼 글자색) */
	function inkFor(hex: string) {
		const c = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255).map((v) => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4));
		const l = 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
		return 1.05 / (l + 0.05) >= 4.5 ? '#fff' : '#172033';
	}

	/** 고르기 전 보기: 구글 글꼴은 보기 글자만 담은 작은 파일로 받는다 */
	function preview(f: FontOption) {
		if (!f.css) return;
		const url = new URL(f.css);
		if (url.host === 'fonts.googleapis.com') url.searchParams.set('text', SAMPLE + f.name);
		loadFontCss(url.toString());
	}

	async function save(e: SubmitEvent) {
		e.preventDefault();
		if (!s) return;
		if (!valid) return toast.show('포인트 색은 #1d5b8f 처럼 # 과 여섯 자리로 적어 주세요.', true);
		saving = true;
		try {
			const r = await api.put<Settings>('/settings', {
				site_name: s.site_name.trim(),
				accent_color: color.toLowerCase(),
				font,
				quota_mb: Number(s.quota_mb),
				upload_max_mb: Number(s.upload_max_mb),
				image_large: Number(s.image_large),
				image_thumb: Number(s.image_thumb),
				image_quality: Number(s.image_quality),
				trash_days: Number(s.trash_days),
				external_images: !!s.external_images,
				file_exts: exts
			});
			s = r;
			exts = r.file_exts.join(', ');
			color = r.accent_color;
			font = r.font;
			// 바뀐 색을 관리 화면에도 바로 (대비를 맞춘 값은 서버가 계산)
			const me = await api.get<{ accent: Accent; font: FontUse; site_name: string }>('/me');
			applyAccent(me.accent);
			applyFont(me.font);
			if (api.info) {
				api.info.site_name = r.site_name;
				api.info.file_exts = r.file_exts;
				api.info.upload_limit = r.upload_limit;
				api.info.accent = me.accent;
			}
			toast.show('설정을 저장했습니다.');
		} catch (e) {
			toast.show(errMsg(e), true);
		} finally {
			saving = false;
		}
	}
</script>

<div class="page-head"><h1>설정</h1></div>

{#if !api.isAdmin}
	<p class="notice warn">게시판 관리자만 볼 수 있습니다.</p>
{:else if error}
	<p class="notice bad">{error}</p>
{:else if !s}
	<p class="muted">불러오는 중…</p>
{:else}
	<form onsubmit={save}>
		<section class="panel">
			<h2><Settings2 />일반</h2>
			<label class="field">
				<span>사이트 이름</span>
				<input type="text" bind:value={s.site_name} maxlength="60" />
				<span class="hint">게시판 화면의 제목 끝과 카카오톡 미리보기에 쓰입니다.</span>
			</label>
			<label class="field narrow last">
				<span>휴지통 보관 기간 (일)</span>
				<input type="number" bind:value={s.trash_days} min="1" max="365" />
				<span class="hint">지난 글은 사진·첨부와 함께 저절로 지워집니다.</span>
			</label>
		</section>

		<section class="panel">
			<h2><Palette />포인트 색</h2>
			<p class="muted small">버튼, 상단 고정 표시, 지금 보는 메뉴와 쪽 번호에 쓰는 색입니다. 교회 사이트의 대표 색을 넣으세요. 나머지는 회색으로 둡니다.</p>
			<div class="accent">
				<div class="pick">
					<input type="color" value={shown} oninput={(e) => (color = e.currentTarget.value)} aria-label="색 고르기" />
					<input type="text" bind:value={color} placeholder={DEFAULT} maxlength="7" aria-label="색 값" class:bad={!valid} />
					{#if color}<button type="button" class="ghost sm" onclick={() => (color = '')}><RotateCcw />기본 색</button>{/if}
				</div>
				<div class="preview" style="--p: {shown}; --p-ink: {inkFor(shown)}" aria-hidden="true">
					<span class="p-btn"><PenLine />글쓰기</span>
					<span class="p-row"><Pin />성탄 예배 안내</span>
					<span class="p-page"><b>1</b><i>2</i><i>3</i></span>
				</div>
			</div>
			<span class="hint">{valid ? '밝은 색이면 글자로 쓸 때 저절로 조금 어둡게 바꿔 읽기 쉽게 합니다.' : '# 과 여섯 자리로 적어 주세요. 예: #1d5b8f'}</span>
		</section>

		<section class="panel">
			<h2><TypeIcon />글꼴</h2>
			<p class="muted small">방문자 화면의 게시판 글자 전체와 글쓰기 편집기 본문에 쓰는 글꼴입니다. 모두 교회·상업용으로도 무료인 글꼴(SIL 오픈 폰트 라이선스)이고, 웹폰트는 방문자가 처음 볼 때 한 번 내려받습니다.</p>
			<div class="fonts" role="radiogroup" aria-label="글꼴">
				{#each s.fonts as f (f.key)}
					<label class="font" class:on={font === f.key}>
						<input type="radio" name="font" value={f.key} bind:group={font} />
						<span class="f-name">{f.name}{#if f.css}<small>{f.kind === 'serif' ? '명조' : '고딕'}</small>{/if}</span>
						<span class="f-body">
							<span class="f-sample" style:font-family={f.family}>{SAMPLE}</span>
							<span class="hint">{f.note}</span>
						</span>
					</label>
				{/each}
			</div>
			<span class="hint">사이트 CSS 에서 <code>--rb-font</code> 를 정하면 그쪽이 이깁니다.</span>
		</section>

		<section class="panel">
			<h2><HardDrive />저장 공간과 올리기</h2>
			<div class="grid2">
				<label class="field">
					<span>전체 저장 공간 (MB)</span>
					<input type="number" bind:value={s.quota_mb} min="100" />
					<span class="hint">이만큼 차면 더 올리지 못하게 막습니다. 호스팅 용량보다 작게 정하세요.</span>
				</label>
				<label class="field">
					<span>한 파일 최대 크기 (MB)</span>
					<input type="number" bind:value={s.upload_max_mb} min="1" />
					<span class="hint">지금 실제로 올릴 수 있는 크기: {size(s.upload_limit)} (서버 PHP 설정과 비교해 작은 값)</span>
				</label>
			</div>
			<label class="field last">
				<span>첨부할 수 있는 파일 형식</span>
				<textarea bind:value={exts} rows="2"></textarea>
				<span class="hint">쉼표로 나눠 적습니다. 보안 때문에 php, html, svg, js 같은 형식은 넣을 수 없습니다.</span>
			</label>
		</section>

		<section class="panel">
			<h2><Image />사진</h2>
			<p class="muted small">올린 사진은 WebP 두 장(보기용·목록용)으로 줄여 저장하고 원본은 남기지 않습니다. 바꾼 값은 앞으로 올리는 사진부터 적용됩니다.</p>
			<label class="check ext">
				<input type="checkbox" bind:checked={s.external_images} />
				본문에 다른 사이트의 사진 주소도 넣을 수 있게 하기
			</label>
			<span class="hint ext-hint">끄면 이 게시판에 올린 사진만 본문에 남습니다. 다른 사이트의 사진은 그 사이트가 지우거나 바꾸면 글에서도 사라지거나 바뀝니다. 끈 뒤에 저장하는 글부터 적용됩니다.</span>
			<div class="grid3">
				<label class="field last">
					<span>보기용 긴 변 (px)</span>
					<input type="number" bind:value={s.image_large} min="800" max="4096" />
				</label>
				<label class="field last">
					<span>목록용 긴 변 (px)</span>
					<input type="number" bind:value={s.image_thumb} min="160" max="1200" />
				</label>
				<label class="field last">
					<span>화질 (50~95)</span>
					<input type="number" bind:value={s.image_quality} min="50" max="95" />
				</label>
			</div>
		</section>

		<div class="foot">
			<button type="submit" class="primary" disabled={saving}><Save />저장</button>
			<span class="muted small">raju-board {api.info?.version}</span>
		</div>
	</form>
{/if}

<style>
	.ext-hint {
		margin: 4px 0 20px 26px;
	}
	.narrow input {
		max-width: 240px;
	}
	.field.last {
		margin-bottom: 0;
	}
	.grid3 {
		display: grid;
		grid-template-columns: repeat(3, 1fr);
		gap: 16px;
	}
	.accent {
		display: flex;
		align-items: center;
		gap: 16px 32px;
		flex-wrap: wrap;
	}
	.pick {
		display: flex;
		align-items: center;
		gap: 8px;
	}
	.pick input[type='color'] {
		width: 44px;
		height: 40px;
		padding: 2px;
		border: 1px solid var(--line-strong);
		border-radius: var(--r-s);
		background: var(--panel);
		cursor: pointer;
	}
	.pick input[type='text'] {
		width: 120px;
		font-family: ui-monospace, 'Cascadia Mono', Consolas, monospace;
		font-size: 14px;
	}
	.pick input.bad {
		border-color: var(--err-ink);
	}
	.preview {
		display: flex;
		align-items: center;
		gap: 20px;
		padding: 12px 16px;
		border: 1px solid var(--line);
		border-radius: var(--r-m);
		font-size: 14px;
	}
	.p-btn {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		height: 36px;
		padding: 0 14px;
		border-radius: var(--r-s);
		background: var(--p);
		color: var(--p-ink);
		font-weight: 500;
	}
	.p-row {
		display: inline-flex;
		align-items: center;
		gap: 6px;
		font-weight: 600;
	}
	.p-row :global(svg.lucide) {
		color: var(--p);
		width: 16px;
		height: 16px;
	}
	.p-btn :global(svg.lucide) {
		width: 16px;
		height: 16px;
	}
	.p-page {
		display: inline-flex;
		gap: 4px;
	}
	.p-page b,
	.p-page i {
		width: 30px;
		height: 30px;
		display: inline-flex;
		align-items: center;
		justify-content: center;
		border-radius: 6px;
		font-style: normal;
		font-weight: 500;
		color: var(--ink-2);
	}
	.p-page b {
		background: color-mix(in srgb, var(--p) 9%, #fff);
		color: var(--p);
		font-weight: 600;
	}
	.fonts {
		margin: 4px 0 12px;
		border-top: 1px solid var(--line);
	}
	.font {
		display: grid;
		grid-template-columns: 20px 200px 1fr;
		align-items: start;
		gap: 4px 12px;
		padding: 12px 4px;
		border-bottom: 1px solid var(--line);
		cursor: pointer;
	}
	.font input {
		margin: 4px 0 0;
		accent-color: var(--accent);
	}
	.f-name {
		display: inline-flex;
		align-items: baseline;
		gap: 8px;
		font-size: 14px;
		font-weight: 500;
		color: var(--ink-2);
	}
	.f-name small {
		font-size: 12px;
		font-weight: 400;
		color: var(--muted);
	}
	.font.on .f-name {
		color: var(--accent-text);
		font-weight: 600;
	}
	.f-body {
		display: flex;
		flex-direction: column;
		gap: 2px;
		min-width: 0;
	}
	.f-sample {
		font-size: 18px;
		line-height: 1.5;
		color: var(--ink);
	}
	.font .hint {
		margin: 0;
	}
	.foot {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 12px;
		margin-top: 8px;
	}
	@media (max-width: 640px) {
		.grid3 {
			grid-template-columns: 1fr;
		}
		.preview {
			flex-wrap: wrap;
		}
		.font {
			grid-template-columns: 20px 1fr;
		}
		.f-body {
			grid-column: 2;
		}
	}
</style>
