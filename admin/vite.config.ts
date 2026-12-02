import adapter from '@sveltejs/adapter-static';
import { sveltekit } from '@sveltejs/kit/vite';
import { defineConfig } from 'vite';

// 관리 화면은 서버의 /board/admin/ 에 정적 파일로 올라간다(빌드 결과: ../server/admin).
// 주소는 # 뒤에 두어(#/posts/12) 게시판을 어느 폴더에 설치하든 그대로 동작하고, 서버의 주소 다시 쓰기가 필요 없다.
export default defineConfig({
	plugins: [
		sveltekit({
			compilerOptions: {
				runes: ({ filename }) => (filename.split(/[/\\]/).includes('node_modules') ? undefined : true)
			},
			adapter: adapter({ pages: '../server/admin', assets: '../server/admin', fallback: undefined, strict: false }),
			router: { type: 'hash' },
			paths: { relative: true },
			version: { name: '0.1.0' }
		})
	],
	// 개발: 시험 사이트(php tests/run.php --serve, 8096)에 /board 와 /auth 를 넘긴다
	server: { port: 5176, proxy: { '/board': 'http://127.0.0.1:8096', '/auth': 'http://127.0.0.1:8096' } }
});
