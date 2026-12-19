<?php
namespace Kanboard\Plugin\Quorum\Schema;

const VERSION = 1;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS quorum_polls (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        project_id INTEGER NOT NULL,
        organizer_id INTEGER NULL,
        title VARCHAR(200) NOT NULL,
        note TEXT NOT NULL,
        length INTEGER NOT NULL,
        zone VARCHAR(64) NOT NULL,
        status VARCHAR(10) NOT NULL,
        final_option_id INTEGER NULL,
        task_id INTEGER NULL,
        task_ref VARCHAR(64) NULL,
        form_key CHAR(32) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        created_at INTEGER NOT NULL,
        UNIQUE (project_id, form_key),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
        FOREIGN KEY (organizer_id) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (task_id) REFERENCES tasks(id) ON DELETE SET NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS quorum_poll_list ON quorum_polls (project_id, status, id)');
    $pdo->exec('CREATE TABLE IF NOT EXISTS quorum_options (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        poll_id INTEGER NOT NULL,
        starts_at INTEGER NOT NULL,
        withdrawn INTEGER NOT NULL DEFAULT 0,
        UNIQUE (poll_id, starts_at),
        FOREIGN KEY (poll_id) REFERENCES quorum_polls(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS quorum_answers (
        option_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        answer VARCHAR(5) NOT NULL,
        answered_at INTEGER NOT NULL,
        PRIMARY KEY (option_id, user_id),
        FOREIGN KEY (option_id) REFERENCES quorum_options(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS quorum_answer_user ON quorum_answers (user_id)');
}
