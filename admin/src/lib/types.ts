// 서버(server/api/index.php)가 돌려주는 자료의 모양

export type Me = {
	id: number;
	login_id: string;
	name: string;
	member_verified: boolean;
	is_admin: boolean;
	is_super: boolean;
	is_demo: boolean;
};

export type MePayload = {
	version: string;
	site_name: string;
	accent: Accent;
	font: FontUse;
	me: Me | null;
	csrf: string | null;
	login: { reason: string; url: string; message: string } | null;
	auth_home: string;
	site_url: string;
	board_url: string;
	kinds: Record<Kind, string>;
	read_levels: Record<ReadLevel, string>;
	comment_levels: Record<string, string>;
	upload_limit: number;
	file_exts: string[];
	storage: { used: number; quota: number; level: StorageLevel } | null;
	update: { version: string; url: string } | null;
};

export type Kind = 'normal' | 'gallery' | 'video' | 'files';
export type ReadLevel = 'public' | 'login' | 'member' | 'private';
export type Role = 'reader' | 'writer' | 'editor';

export type Board = {
	id: number;
	slug: string;
	name: string;
	kind: Kind;
	description: string;
	read_level: ReadLevel;
	comment_level: string;
	per_page: number;
	sort_order: number;
	enabled: boolean | number;
	options: { show_author?: boolean; show_views?: boolean; icon?: string };
	url: string;
	my_role?: 'admin' | Role | null;
	can_write?: boolean;
	post_count?: number;
	/** 휴지통 글까지 센 수 (종류 바꾸기·지우기 판단) */
	post_total?: number;
};

export type PostState = 'published' | 'scheduled' | 'draft' | 'trash';

export type PostRow = {
	id: number;
	board_id: number;
	board_name: string;
	board_slug: string;
	account_id: number;
	author_name: string;
	title: string;
	status: 'draft' | 'published';
	state: PostState;
	published_at: string | null;
	pinned: boolean | number;
	pinned_until: string | null;
	views: number;
	created_at: string;
	updated_at: string;
	deleted_at: string | null;
	/** 휴지통에서 되살릴 수 있는가 (편집자가 지운 글은 편집자만) */
	can_restore: boolean;
};

export type PostList = { items: PostRow[]; total: number; page: number; pages: number };

export type FileItem = {
	id: number;
	kind: 'image' | 'file';
	name: string;
	size: number;
	width: number | null;
	height: number | null;
	caption: string;
	sort_order: number;
	downloads: number;
	url: string;
	thumb: string | null;
	inline: string;
};

export type Post = {
	warnings?: string[];
	id: number;
	board_id: number;
	account_id: number;
	author_name: string;
	title: string;
	body: string;
	status: 'draft' | 'published';
	state: PostState;
	published_at: string | null;
	pinned: boolean;
	pinned_until: string | null;
	video_id: string | null;
	video_title: string | null;
	cover_file_id: number | null;
	views: number;
	created_at: string;
	updated_at: string;
	deleted_at: string | null;
	url: string;
	can_edit: boolean;
	can_restore: boolean;
	can_pin: boolean;
	images: FileItem[];
	files: FileItem[];
};

export type Member = { account_id: number; role: Role; name: string | null; login_id: string | null };
export type UserHit = { account_id: number; name: string; login_id: string; member_verified: boolean };

export type Accent = { accent: string; ink: string; text: string; custom: boolean };

/** 지금 쓰는 글꼴 (css 가 null 이면 내려받지 않음, family 'inherit' 은 사이트 글꼴 따르기) */
export type FontUse = { key: string; family: string; css: string | null };
export type FontOption = FontUse & { name: string; kind: 'sans' | 'serif'; note: string };

export type Settings = {
	site_name: string;
	accent_color: string;
	font: string;
	fonts: FontOption[];
	quota_mb: number;
	upload_max_mb: number;
	image_large: number;
	image_thumb: number;
	image_quality: number;
	trash_days: number;
	external_images: boolean;
	file_exts: string[];
	upload_limit: number;
};

export type StorageLevel = 'ok' | 'warn' | 'full';

export type StorageSummary = {
	quota: number;
	used: number;
	percent: number;
	level: StorageLevel;
	kinds: Record<'image' | 'file', { count: number; bytes: number }>;
	boards: { id: number; name: string; slug: string; kind: Kind; count: number; bytes: number }[];
	trash: { posts: number; bytes: number; days: number };
	db: { board: number | null; all: number | null };
};

export type StorageFile = {
	id: number;
	kind: 'image' | 'file';
	name: string;
	size: number;
	created_at: string;
	thumb: string | null;
	url: string;
	post_id: number | null;
	post_title: string | null;
	post_state: PostState | null;
	board_id: number | null;
	board_name: string | null;
};

export type StorageScan = {
	unused: { items: StorageFile[]; bytes: number };
	orphans: { items: { path: string; size: number; modified: string }[]; bytes: number };
	missing: { items: StorageFile[] };
	disk: number;
	recorded: number;
	limit: number;
};

export type LogItem = { id: number; account_id: number | null; name: string | null; action: string; target: string; detail: string; ip: string; created_at: string };
export type LogPage = { items: LogItem[]; total: number; page: number; pages: number };
