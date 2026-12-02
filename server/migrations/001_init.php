<?php
declare(strict_types=1);

// 처음 구조. 표 앞글자는 rb_ 고정. MariaDB 기본 문자셋이 utf8mb3 인 호스팅이 있어 표마다 utf8mb4 를 적는다.
// 사람은 raju-auth 계정 번호(account_id)로만 가리킨다 (raju-auth 표에 외래 키를 걸지 않는다: 서로 따로 갱신되므로).

return function (PDO $pdo): void {
    $opt = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_meta (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) $opt");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_settings (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL) $opt");

    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_boards (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        slug VARCHAR(40) NOT NULL,
        name VARCHAR(50) NOT NULL,
        kind ENUM('normal','gallery','video','files') NOT NULL DEFAULT 'normal',
        description VARCHAR(300) NOT NULL DEFAULT '',
        read_level ENUM('public','login','member','private') NOT NULL DEFAULT 'public',
        comment_level ENUM('off','member','login') NOT NULL DEFAULT 'off',
        per_page SMALLINT UNSIGNED NOT NULL DEFAULT 15,
        sort_order INT NOT NULL DEFAULT 100,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        options TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_slug (slug)
    ) $opt");

    // 이 프로그램에 들어온 사람 (게시판 역할을 줄 사람을 고를 때). 진짜 정보는 raju-auth 에 있고 여기는 사본.
    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_users (
        account_id INT UNSIGNED PRIMARY KEY,
        login_id VARCHAR(100) NOT NULL DEFAULT '',
        name VARCHAR(50) NOT NULL DEFAULT '',
        member_verified TINYINT(1) NOT NULL DEFAULT 0,
        first_seen_at DATETIME NOT NULL,
        last_seen_at DATETIME NOT NULL,
        KEY ix_name (name)
    ) $opt");

    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_board_members (
        board_id INT UNSIGNED NOT NULL,
        account_id INT UNSIGNED NOT NULL,
        role ENUM('reader','writer','editor') NOT NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (board_id, account_id),
        KEY ix_account (account_id),
        CONSTRAINT fk_rb_members_board FOREIGN KEY (board_id) REFERENCES rb_boards (id) ON DELETE CASCADE
    ) $opt");

    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_posts (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        board_id INT UNSIGNED NOT NULL,
        account_id INT UNSIGNED NOT NULL,
        author_name VARCHAR(50) NOT NULL DEFAULT '',
        title VARCHAR(200) NOT NULL DEFAULT '',
        body MEDIUMTEXT NOT NULL,
        excerpt VARCHAR(300) NOT NULL DEFAULT '',
        status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        published_at DATETIME NULL,
        pinned TINYINT(1) NOT NULL DEFAULT 0,
        pinned_until DATETIME NULL,
        video_id VARCHAR(11) NULL,
        video_title VARCHAR(200) NULL,
        cover_file_id INT UNSIGNED NULL,
        views INT UNSIGNED NOT NULL DEFAULT 0,
        comment_count INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_by INT UNSIGNED NULL,
        deleted_at DATETIME NULL,
        deleted_by INT UNSIGNED NULL,
        KEY ix_list (board_id, status, deleted_at, published_at),
        KEY ix_account (account_id),
        KEY ix_deleted (deleted_at),
        CONSTRAINT fk_rb_posts_board FOREIGN KEY (board_id) REFERENCES rb_boards (id)
    ) $opt");

    // area: pub 웹에서 바로 열림(공개 게시판의 사진) / prv PHP 가 권한 확인 뒤 내려줌. size 는 디스크에 쓴 전체(목록용 사진 포함)
    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_files (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NULL,
        board_id INT UNSIGNED NOT NULL,
        kind ENUM('image','file') NOT NULL,
        area ENUM('pub','prv') NOT NULL,
        path VARCHAR(200) NOT NULL,
        thumb_path VARCHAR(200) NULL,
        orig_name VARCHAR(200) NOT NULL DEFAULT '',
        mime VARCHAR(100) NOT NULL DEFAULT '',
        size BIGINT UNSIGNED NOT NULL DEFAULT 0,
        width INT UNSIGNED NULL,
        height INT UNSIGNED NULL,
        caption VARCHAR(300) NOT NULL DEFAULT '',
        sort_order INT NOT NULL DEFAULT 0,
        downloads INT UNSIGNED NOT NULL DEFAULT 0,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        KEY ix_post (post_id, kind, sort_order),
        KEY ix_board (board_id),
        KEY ix_size (size)
    ) $opt");

    // 댓글: 첫 버전은 화면이 없고 구조만 둔다 (게시판의 comment_level 로 켬)
    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_comments (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NOT NULL,
        parent_id INT UNSIGNED NULL,
        account_id INT UNSIGNED NOT NULL,
        author_name VARCHAR(50) NOT NULL DEFAULT '',
        body TEXT NOT NULL,
        status ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deleted_at DATETIME NULL,
        hidden_by INT UNSIGNED NULL,
        KEY ix_post (post_id, created_at)
    ) $opt");

    $pdo->exec("CREATE TABLE IF NOT EXISTS rb_log (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        account_id INT UNSIGNED NULL,
        action VARCHAR(40) NOT NULL,
        target VARCHAR(60) NOT NULL DEFAULT '',
        detail VARCHAR(500) NOT NULL DEFAULT '',
        ip VARCHAR(45) NOT NULL DEFAULT '',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY ix_created (created_at)
    ) $opt");
};
