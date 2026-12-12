<?php

declare(strict_types=1);

/* @addtogroup network
 * @{
 *
 * @package       Network
 * @author        Michael Tröger <micha@nall-chan.net>
 * @copyright     2018 Michael Tröger
 * @license       https://creativecommons.org/licenses/by-nc-sa/4.0/ CC BY-NC-SA 4.0
 * @version       1.1
 * @example <b>Ohne</b>
 */

/**
 * Helper trait for reading and writing serialized values in the instance buffer
 * without relying on deprecated dynamic PHP properties.
 */
trait MyBufferHelper1
{
    protected function getSerializedBuffer(string $name, mixed $default = null): mixed
    {
        if (str_starts_with($name, 'Multi_')) {
            $indexListRaw = $this->GetBuffer('BufferListe_' . $name);
            if ($indexListRaw === '') {
                return $default;
            }
            $buffers = @unserialize($indexListRaw);
            if (!is_array($buffers)) {
                return $default;
            }
            $lines = '';
            foreach ($buffers as $bufferIndex) {
                $lines .= $this->GetBuffer('Part_' . $name . $bufferIndex);
            }
            if ($lines === '') {
                return $default;
            }
            $unserialized = @unserialize($lines);
            return ($unserialized === false && $lines !== serialize(false)) ? $default : $unserialized;
        }

        $raw = $this->GetBuffer($name);
        if ($raw === '') {
            return $default;
        }
        $unserialized = @unserialize($raw);
        return ($unserialized === false && $raw !== serialize(false)) ? $default : $unserialized;
    }

    protected function setSerializedBuffer(string $name, mixed $value): void
    {
        $data = serialize($value);
        if (str_starts_with($name, 'Multi_')) {
            $oldBuffersRaw = $this->GetBuffer('BufferListe_' . $name);
            $oldBuffers = $oldBuffersRaw !== '' ? (@unserialize($oldBuffersRaw) ?: []) : [];
            if (!is_array($oldBuffers)) {
                $oldBuffers = [];
            }

            $lines = str_split($data, 8000);
            foreach ($lines as $bufferIndex => $bufferLine) {
                $this->SetBuffer('Part_' . $name . $bufferIndex, $bufferLine);
            }

            $newBuffers = array_keys($lines);
            $this->SetBuffer('BufferListe_' . $name, serialize($newBuffers));

            $delBuffers = array_diff($oldBuffers, $newBuffers);
            foreach ($delBuffers as $delBuffer) {
                $this->SetBuffer('Part_' . $name . $delBuffer, '');
            }
            return;
        }

        $this->SetBuffer($name, $data);
    }
}