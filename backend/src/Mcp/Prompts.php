<?php
declare(strict_types=1);

namespace Tincup\Mcp;

/** MCP prompts (offered by clients as slash commands, e.g. /mcp__tincup__summarize_new in Claude Code). */
final class Prompts
{
    public static function definitions(): array
    {
        return [[
            'name' => 'summarize_new',
            'title' => 'Summarize new articles',
            'description' => 'Summarize the new (unread) articles of all or some subscribed newsgroups, or everything since a date.',
            'arguments' => [
                ['name' => 'groups', 'description' => 'Newsgroups, comma separated, "prefix.*" allowed (default: all subscribed groups)', 'required' => false],
                ['name' => 'since', 'description' => 'Instead of unread articles: everything since a date (2026-01-31) or a period (24h, 3d, 2w)', 'required' => false],
            ],
        ]];
    }

    /** @param array<string, mixed> $args */
    public static function get(string $name, array $args): array
    {
        if ($name !== 'summarize_new') {
            throw new McpError(-32602, "Unknown prompt: $name");
        }
        $groups = trim(is_string($args['groups'] ?? null) ? $args['groups'] : '');
        $since = trim(is_string($args['since'] ?? null) ? $args['since'] : '');
        $call = [];
        if ($groups !== '') {
            $call[] = 'groups = ' . json_encode(array_values(array_filter(array_map('trim', explode(',', $groups)))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($since !== '') {
            $call[] = 'since = ' . json_encode($since, JSON_UNESCAPED_UNICODE);
        }
        $scope = ($since !== '' ? "everything posted since $since" : 'the unread articles')
            . ($groups !== '' ? " in $groups" : ' in my subscribed newsgroups');
        $text = <<<TXT
            Summarize $scope.

            Use the Tincup tool get_new_articles{call} to read them. If the result says more articles are
            available, call it again with the given offset until you have read everything.

            Then write a summary per newsgroup, organised by topic/thread rather than article by article:
            - what is being discussed and the main positions, with the people making them
            - decisions, announcements, releases or answers that were reached
            - open questions nobody has answered yet
            - anything that addresses me directly or replies to something I wrote (my own articles are
              marked "(you)", replies to them "reply to you")
            Mention the thread subject for each point so I can find it. Keep quiet threads (a single
            short message, off-topic noise, spam) to a one-line mention or skip them. If a group's last
            sync is old, say so.
            TXT;
        $text = str_replace('{call}', $call ? ' (' . implode(', ', $call) . ')' : '', $text);
        return [
            'description' => 'Summary of new newsgroup articles',
            'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]],
        ];
    }
}
