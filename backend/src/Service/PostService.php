<?php
declare(strict_types=1);

namespace Tincup\Service;

use Tincup\App;
use Tincup\Http\HttpException;
use Tincup\Mime\MessageBuilder;
use Tincup\Nntp\NntpException;

final class PostService
{
    public function __construct(
        private readonly App $app,
        private readonly ServerService $servers,
        private readonly ArticleService $articles,
    ) {
    }

    /**
     * @param string[] $newsgroups
     * @param array<int, array{filename:string, contentType:string, data:string}> $attachments
     */
    public function post(int $userId, int $serverId, array $newsgroups, string $subject, string $body,
                         ?int $replyToArticleId, array $attachments, ?string $followupTo = null): array
    {
        $server = $this->servers->get($userId, $serverId);
        $newsgroups = array_values(array_unique(array_filter(array_map('trim', $newsgroups), static fn($g) => $g !== '')));
        if ($newsgroups === []) {
            throw new HttpException(422, 'no_newsgroups', 'Please select at least one newsgroup');
        }
        foreach ($newsgroups as $g) {
            if (!preg_match('/^[a-zA-Z0-9+\-_.]+$/', $g)) {
                throw new HttpException(422, 'invalid_group', 'Invalid newsgroup name: ' . $g);
            }
        }
        $subject = trim($subject);
        if ($subject === '') {
            throw new HttpException(422, 'no_subject', 'Please enter a subject');
        }
        if (trim($body) === '' && $attachments === []) {
            throw new HttpException(422, 'empty_body', 'The message is empty');
        }
        if ($server['from_email'] === '') {
            throw new HttpException(422, 'no_identity', 'Please set your name and email address in the server settings first');
        }

        $references = [];
        if ($replyToArticleId) {
            $parent = $this->articles->getArticle($userId, $replyToArticleId);
            if ((int)$parent['server_id'] !== $serverId) {
                throw new HttpException(422, 'server_mismatch', 'The referenced article belongs to another server');
            }
            $references = $parent['refs'] ? explode(' ', $parent['refs']) : [];
            $references[] = $parent['message_id'];
        }

        $builder = new MessageBuilder(
            $server['from_name'] ?: $server['from_email'],
            $server['from_email'],
            $newsgroups,
            $subject,
            $body,
            $references,
            $this->app->config('message_id_domain'),
            App::USER_AGENT,
        );
        if ($followupTo !== null && trim($followupTo) !== '') {
            $builder->addHeader('Followup-To', trim($followupTo));
        }
        foreach ($attachments as $a) {
            $builder->addAttachment($a['filename'], $a['contentType'], $a['data']);
        }
        $built = $builder->build();

        $client = $this->servers->client($server, 30);
        try {
            $client->connect();
            $response = $client->post($built['raw']);
        } catch (NntpException $e) {
            throw new HttpException(502, 'post_failed', $e->getMessage());
        } finally {
            $client->disconnect();
        }
        return ['ok' => true, 'messageId' => $built['messageId'], 'serverResponse' => $response];
    }
}
