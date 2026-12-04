<?php

namespace MelisCms\DynamicTool;

use Laminas\Db\Sql\Sql;
use MelisDynamicTool\Field\AbstractInputType;

/**
 * "MelisCms page", an input type of the dynamic tools (melis-dynamic-tool, Mantis 0011724): a field
 * holding the id of a page of the site tree, picked in that tree. Declared in module.config.php
 * ('melis_dynamic_tool' > 'inputs' > 'page'): offered only while MelisCms is active, for a column of
 * whole numbers. Its React half (the tree picker) is registered by the MelisCms brick
 * (ui-react/src/dynamic-tool-page-input.tsx).
 *
 * Its own setting: root = the page whose branch the pages are picked in (none = every site).
 */
class PageInputType extends AbstractInputType
{
    /** Most levels walked up the tree from a page (a loop in the tree stops there). */
    private const MAX_DEPTH = 50;

    public function getKinds(): array
    {
        return ['integer'];
    }

    public function getLabel(): string
    {
        return 'tr_meliscms_dynamic_tool_input_page';
    }

    public function cleanParams(array $raw): array
    {
        $root = is_scalar($raw['root'] ?? null) && preg_match('/^[1-9][0-9]{0,9}$/', (string) $raw['root']) ? (int) $raw['root'] : null;

        return $root ? ['root' => $root] : [];
    }

    public function checkParams(array $column, array $params): ?string
    {
        if (!empty($params['root']) && $this->fatherOf((int) $params['root']) === null) {
            return $this->tr('tr_meliscms_dynamic_tool_page_root_unknown');
        }

        return null;
    }

    public function getMeta(array $params): array
    {
        return ['root' => $params['root'] ?? null];
    }

    /** A page of the tree; under the root page when the field has one. */
    public function checkValue(array $params, string $text): ?string
    {
        if (!preg_match('/^[1-9][0-9]{0,9}$/', $text) || $this->fatherOf((int) $text) === null) {
            return 'tr_meliscms_dynamic_tool_page_unknown';
        }
        $root = (int) ($params['root'] ?? 0);
        if ($root && (int) $text !== $root) {
            // Up the tree from the page until the root page (or the top).
            $page = (int) $text;
            for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
                $page = $this->fatherOf($page);
                if ($page === null || $page <= 0) {
                    return 'tr_meliscms_dynamic_tool_page_outside';
                }
                if ($page === $root) {
                    return null;
                }
            }
            return 'tr_meliscms_dynamic_tool_page_outside';
        }

        return null;
    }

    /** The father of a page in the tree (-1 for the top of a site), or null when the page is not in the tree. */
    private function fatherOf(int $page): ?int
    {
        $sql    = new Sql($this->serviceManager->get('Laminas\Db\Adapter\Adapter'));
        $select = $sql->select('melis_cms_page_tree')->columns(['father' => 'tree_father_page_id'])->where(['tree_page_id' => $page])->limit(1);
        $row    = $sql->prepareStatementForSqlObject($select)->execute()->current();

        return $row ? (int) $row['father'] : null;
    }

    private function tr(string $key): string
    {
        return $this->serviceManager->get('translator')->translate($key);
    }
}
