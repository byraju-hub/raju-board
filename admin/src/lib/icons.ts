// 게시판 아이콘: 이름 → 그림, 고르는 목록(board-icons.json 과 같은 이름. 서버 방문자 화면의 그림은 scripts/icons-php.mjs 가 같은 목록으로 만든다)
import type { Component } from 'svelte';
import {
	Megaphone, Newspaper, Bell, Calendar, Mic, Video, Clapperboard, Music, Images, Camera, FileText, FolderOpen, BookOpen, BookOpenText,
	Library, School, GraduationCap, Baby, Smile, Users, HeartHandshake, HandHeart, Gift, Sprout, Star, MessageCircle, Church, Cross, House,
	Bookmark, SquarePlay
} from '@lucide/svelte';
import list from './board-icons.json';
import type { Kind } from './types.ts';

const MAP: Record<string, Component> = {
	megaphone: Megaphone, newspaper: Newspaper, bell: Bell, calendar: Calendar, mic: Mic, video: Video, clapperboard: Clapperboard, music: Music,
	images: Images, camera: Camera, 'file-text': FileText, 'folder-open': FolderOpen, 'book-open': BookOpen, 'book-open-text': BookOpenText,
	library: Library, school: School, 'graduation-cap': GraduationCap, baby: Baby, smile: Smile, users: Users, 'heart-handshake': HeartHandshake,
	'hand-heart': HandHeart, gift: Gift, sprout: Sprout, star: Star, 'message-circle': MessageCircle, church: Church, cross: Cross, house: House,
	bookmark: Bookmark
};

export const BOARD_ICONS: { key: string; label: string; icon: Component }[] = (list as [string, string][]).map(([key, label]) => ({ key, label, icon: MAP[key] }));

const KIND_DEFAULT: Record<Kind, Component> = { normal: FileText, gallery: Images, video: SquarePlay, files: FolderOpen };

/** 게시판에 정한 아이콘, 없으면 종류의 기본 아이콘 */
export function boardIcon(b: { kind: Kind; options?: { icon?: string } }): Component {
	return (b.options?.icon && MAP[b.options.icon]) || KIND_DEFAULT[b.kind];
}
