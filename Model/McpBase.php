<?php
namespace Kanboard\Plugin\Quorum\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * What the MCP handlers of every Life OS plugin share. The same in each of them apart from the namespace.
 * McpServer has authenticated a named token and checked argument types, but not who may do what.
 */
abstract class McpBase extends Base
{
    private const DEFAULT_LIMIT = 25;
    private const MAX_LIMIT = 50;
    private const MAX_LIST_TEXT = 300;

    /** Handler names from mcp-tools.json => closures. Each one starts with caller(). */
    abstract public function handlers(): array;

    /** The signed-in user's id. McpServer signs in after Kanboard has set the timezone, so it is set again here. */
    protected function caller(): int
    {
        $user = (int) $this->userSession->getId();
        if ($user < 1 || !$this->userModel->isActive($user)) {
            $this->deny();
        }
        $this->timezoneModel->setCurrentTimezone();
        return $user;
    }

    /** One page of $rows as items, with next_offset null on the last one. */
    protected function page(array $rows, array $args, ?callable $shape = null): array
    {
        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        $offset = $args['offset'] ?? 0;
        $this->check(array_filter([
            'limit' => $limit < 1 || $limit > self::MAX_LIMIT ? 'Use 1 to '.self::MAX_LIMIT.'.' : '',
            'offset' => $offset < 0 ? 'Use 0 or more.' : '',
        ]));
        $page = array_slice(array_values($rows), $offset, $limit);
        return ['items' => $shape ? array_map($shape, $page) : $page,
            'next_offset' => count($rows) > $offset + $limit ? $offset + $limit : null];
    }

    /** Cuts long text in a list row and says so. */
    protected static function clip(array $row): array
    {
        foreach ($row as $key => $value) {
            if (is_string($value) && mb_strlen($value) > self::MAX_LIST_TEXT) {
                $row[$key] = mb_substr($value, 0, self::MAX_LIST_TEXT);
                $row['truncated'] = true;
            }
        }
        return $row;
    }

    /** The stored key of a create, the same for a repeated request_key and random without one. */
    protected function requestKey(array $args): string
    {
        $key = $args['request_key'] ?? '';
        return $key === '' ? bin2hex(random_bytes(16)) : substr(hash('sha256', 'mcp:'.$this->userSession->getId().':'.$key), 0, 32);
    }

    /** @param array<string, string> $errors field => message, as the models return them */
    protected function check(array $errors): void
    {
        if ($errors) {
            $this->refuse(implode('; ', array_map(static fn ($field, $message) => "$field: $message", array_keys($errors), $errors)));
        }
    }

    /** The caller reads this message. */
    protected function refuse(string $message): never
    {
        throw new InvalidArgumentException($message);
    }

    /** One answer for a missing, foreign or forbidden id, so a caller cannot tell them apart. */
    protected function deny(): never
    {
        throw new AccessDeniedException();
    }
}
