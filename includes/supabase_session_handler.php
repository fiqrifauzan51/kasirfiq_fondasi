<?php

final class SupabaseSessionHandler implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    private $cachedPayloads = array();

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        if (array_key_exists($id, $this->cachedPayloads)) {
            return $this->cachedPayloads[$id];
        }

        $row = $this->findSession($id);
        if ($row === null) {
            return '';
        }

        $payload = base64_decode($row['payload'], true);
        if ($payload === false) {
            throw new RuntimeException('Supabase session payload is invalid.');
        }

        $this->cachedPayloads[$id] = $payload;
        return $payload;
    }

    public function write(string $id, string $data): bool
    {
        $client = getSupabaseClient();
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', time() + max(1, (int)ini_get('session.gc_maxlifetime')));
        $client->insert(
            'app_sessions',
            array(array(
                'session_id' => $id,
                'payload' => base64_encode($data),
                'expires_at' => $expiresAt,
            )),
            array('on_conflict' => 'session_id'),
            'resolution=merge-duplicates,return=minimal'
        );

        $this->cachedPayloads[$id] = $data;
        return true;
    }

    public function destroy(string $id): bool
    {
        getSupabaseClient()->delete('app_sessions', array('session_id' => 'eq.' . $id), 'return=minimal');
        unset($this->cachedPayloads[$id]);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        getSupabaseClient()->delete('app_sessions', array(
            'expires_at' => 'lt.' . gmdate('Y-m-d\TH:i:s\Z'),
        ), 'return=minimal');

        return 0;
    }

    public function validateId(string $id): bool
    {
        $row = $this->findSession($id);
        if ($row === null) {
            return false;
        }

        $payload = base64_decode($row['payload'], true);
        if ($payload === false) {
            throw new RuntimeException('Supabase session payload is invalid.');
        }

        $this->cachedPayloads[$id] = $payload;
        return true;
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return $this->write($id, $data);
    }

    private function findSession(string $id)
    {
        return supabase_first(getSupabaseClient(), 'app_sessions', array(
            'select' => 'payload',
            'session_id' => 'eq.' . $id,
            'expires_at' => 'gt.' . gmdate('Y-m-d\TH:i:s\Z'),
        ));
    }
}
