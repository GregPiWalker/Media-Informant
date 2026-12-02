<?php
declare(strict_types=1);

/**
 * Help topics. The list is alphabetical by title.
 *
 * Add a section by appending one entry and a view at views/mobile/help/{body}.php.
 *
 * @return list<array{id: string, title: string, summary: string, body: string}>
 */
function help_topics(): array
{
    $topics = [
        [
            'id' => 'commands',
            'title' => 'Commands',
            'summary' => 'The menu on a movie, disc, show, or folder page.',
            'body' => 'commands',
        ],
        [
            'id' => 'genre-view',
            'title' => 'Genre View',
            'summary' => 'Browse by genre, then open that genre as a list or posters.',
            'body' => 'genre-view',
        ],
        [
            'id' => 'installation',
            'title' => 'Installation',
            'summary' => 'Where to find the install guide.',
            'body' => 'installation',
        ],
        [
            'id' => 'list-view',
            'title' => 'List View',
            'summary' => 'The table of titles, its filters, and its columns.',
            'body' => 'list-view',
        ],
        [
            'id' => 'playback',
            'title' => 'Playback',
            'summary' => 'Play on Kodi or in VLC, and how a play is remembered.',
            'body' => 'playback',
        ],
        [
            'id' => 'poster-view',
            'title' => 'Poster View',
            'summary' => 'Poster cards, sorting, and the same catalog filters.',
            'body' => 'poster-view',
        ],
        [
            'id' => 'scan',
            'title' => 'Scan',
            'summary' => 'How a video scan chooses files, looks them up, and asks Grok.',
            'body' => 'scan',
        ],
        [
            'id' => 'search',
            'title' => 'Search',
            'summary' => 'Find a title in the catalog, or ask Smart Search a question.',
            'body' => 'search',
        ],
        [
            'id' => 'tools',
            'title' => 'Tools',
            'summary' => 'Rename Group, Smart Rename, and Trash on the Tools page.',
            'body' => 'tools',
        ],
    ];
    usort($topics, static function (array $a, array $b): int {
        return strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
    });
    return $topics;
}

/**
 * @return array{id: string, title: string, summary: string, body: string}|null
 */
function help_topic(string $id): ?array
{
    foreach (help_topics() as $topic) {
        if ($topic['id'] === $id) {
            return $topic;
        }
    }
    return null;
}

function help_topic_body_path(array $topic): string
{
    $body = (string) ($topic['body'] ?? '');
    if ($body === '' || !preg_match('/^[a-z0-9-]+$/', $body)) {
        return '';
    }
    $path = APP_ROOT . '/views/mobile/help/' . $body . '.php';
    return is_file($path) ? $path : '';
}
