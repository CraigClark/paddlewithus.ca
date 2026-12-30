<?php

namespace Drupal\picc_registration\Plugin\views\sort;

use Drupal\views\Attribute\ViewsSort;
use Drupal\views\Plugin\views\sort\SortPluginBase;

/**
 * Sorts by a value, with empty values last in both directions.
 *
 * MySQL puts NULL first in an ascending sort. Program card blocks sort by
 * numbers editors set (a term weight through a relationship, or a display
 * order), and a program with no value should go to the end, not the top.
 */
#[ViewsSort("picc_empty_last")]
class EmptyLast extends SortPluginBase {

  /**
   * {@inheritdoc}
   */
  public function query() {
    $this->ensureMyTable();
    $field = "$this->tableAlias.$this->realField";
    // A formula with its own alias. Views also selects it, so it works with
    // DISTINCT.
    $this->query->addOrderBy(NULL, "CASE WHEN $field IS NULL THEN 1 ELSE 0 END", 'ASC', "{$this->tableAlias}_{$this->realField}_empty");
    $this->query->addOrderBy($this->tableAlias, $this->realField, $this->options['order']);
  }

}
