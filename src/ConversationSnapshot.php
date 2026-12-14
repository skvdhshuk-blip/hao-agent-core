<?php

declare(strict_types=1);

namespace HaoAgent\Core;

use HaoAgent\Core\Loop\MessageQueue;

/** @internal Rebuild data only. A saved conversation cannot supply executable tools. */
final class ConversationSnapshot
{
    private const VERSION = 1;

    /** @param list<Message> $messages */
    public static function encode(array $messages, MessageQueue $inbox): string
    {
        $pending = clone $inbox;

        return json_encode([
            'version' => self::VERSION,
            'messages' => $messages,
            'steer' => $pending->drainSteers(),
            'followUp' => $pending->drainQueue(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array{list<Message>, MessageQueue} */
    public static function decode(string $snapshot): array
    {
        try {
            $data = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (($data['version'] ?? null) !== self::VERSION || ! is_array($data['messages'] ?? null)
                || ! array_is_list($data['messages'])) {
                throw new \InvalidArgumentException('Invalid or unsupported conversation snapshot.');
            }
            $inbox = new MessageQueue();
            $inbox->steer($data['steer'] ?? '');
            $inbox->queue($data['followUp'] ?? '');

            $messages = [];
            $pending = [];
            foreach ($data['messages'] as $row) {
                if (! is_string($row['text'] ?? null)) {
                    throw new \InvalidArgumentException('Invalid message text.');
                }
                $role = $row['role'] ?? null;
                if ($pending !== []) {
                    $call = array_pop($pending);
                    if ($role !== 'tool' || ($row['toolCallId'] ?? null) !== $call->id || ! is_bool($row['isError'] ?? null)) {
                        throw new \InvalidArgumentException('Tool results must match their calls in order.');
                    }
                    $messages[] = Message::tool($call, new ToolResult($row['text'], $row['isError']));
                } elseif ($role === 'user') {
                    $messages[] = Message::user($row['text']);
                } elseif ($role === 'assistant' && $messages !== [] && end($messages)->role !== 'assistant') {
                    $reply = self::assistant($row);
                    $pending = array_reverse($reply->toolCalls);
                    $messages[] = $reply;
                } else {
                    throw new \InvalidArgumentException('Unexpected conversation role.');
                }
            }
            if ($pending !== []) {
                throw new \InvalidArgumentException('A snapshot cannot contain unfinished tool calls.');
            }

            return [$messages, $inbox];
        } catch (\JsonException|\Error $e) {
            throw new \InvalidArgumentException('Invalid conversation snapshot.', previous: $e);
        }
    }

    private static function assistant(array $row): Message
    {
        $calls = $row['toolCalls'] ?? null;
        if (! is_array($calls) || ! array_is_list($calls)) {
            throw new \InvalidArgumentException('Invalid assistant tool calls.');
        }

        return Message::assistant(
            text: $row['text'],
            toolCalls: array_map(static fn (array $call) => new ToolCall(...$call), $calls),
            thinking: $row['thinking'] ?? '',
            providerContent: $row['providerContent'] ?? [],
            finishReason: $row['finishReason'] ?? null,
            usage: isset($row['usage']) ? new Usage(...$row['usage']) : null,
            model: $row['model'] ?? null,
        );
    }
}
