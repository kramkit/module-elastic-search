<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Model\Studio;

use Magento\Backend\Model\Session;
use Magento\Framework\Exception\LocalizedException;

class Drafts
{
    private const EDIT = 'kramkit_search_studio_edit';
    private const IMPORT = 'kramkit_search_studio_import';
    private const PREVIEW = 'kramkit_search_studio_preview';
    private const IMPORT_LIFETIME = 900;

    public function __construct(private readonly Session $session)
    {
    }

    public function saveEditor(int $id, array $data): void
    {
        $safe = [];
        foreach (RuleCatalog::FIELDS as $field) {
            if (isset($data[$field]) && is_string($data[$field]) && mb_check_encoding($data[$field], 'UTF-8')) {
                $safe[$field] = mb_substr($data[$field], 0, 4096);
            }
        }
        $this->session->setData(self::EDIT, ['id' => $id, 'data' => $safe]);
    }

    public function takeEditor(int $id): array
    {
        $draft = $this->session->getData(self::EDIT);
        if (!is_array($draft) || $draft['id'] !== $id) {
            return [];
        }

        $this->session->getData(self::EDIT, true);
        return $draft['data'];
    }

    public function saveComparison(int $id, string $query, int $store, array $comparison): void
    {
        $this->session->setData('kramkit_search_comparison', compact('id', 'query', 'store', 'comparison'));
    }

    public function takeComparison(int $id): array
    {
        $data = $this->session->getData('kramkit_search_comparison', true);
        return is_array($data) && $data['id'] === $id ? $data : [];
    }

    public function stageImport(array $rows): void
    {
        $this->session->setData(self::IMPORT, [
            'rows' => $rows,
            'token' => bin2hex(random_bytes(24)),
            'expires' => time() + self::IMPORT_LIFETIME,
        ]);
    }

    public function getImport(): ?array
    {
        $draft = $this->session->getData(self::IMPORT);
        if ($draft === null || $draft['expires'] <= time()) {
            $this->clearImport();
            return null;
        }

        return $draft;
    }

    public function confirmImport(string $token): array
    {
        $draft = $this->getImport();
        if ($draft === null || !hash_equals($draft['token'], $token)) {
            throw new LocalizedException(__('Upload the CSV again to review the import before confirming.'));
        }

        return $draft['rows'];
    }

    public function clearImport(): void
    {
        $this->session->getData(self::IMPORT, true);
    }

    public function savePreview(string $query, int $store, ?array $result): void
    {
        $this->session->setData(self::PREVIEW, ['query' => $query, 'store' => $store, 'result' => $result]);
    }

    public function takePreview(): array
    {
        return $this->session->getData(self::PREVIEW, true) ?? [];
    }
}
