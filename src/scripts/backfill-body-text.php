<?php

declare(strict_types=1);

use Drupal\Core\Field\FieldItemListInterface;

/**
 * Copies legacy Body text and formats to the core Long text field.
 *
 * Run from the Composer project directory, after importing the new fields:
 *   vendor/bin/drush php:script scripts/backfill-body-text.php
 *   vendor/bin/drush php:script scripts/backfill-body-text.php -- --apply
 *   vendor/bin/drush php:script scripts/backfill-body-text.php -- --verify
 *
 * The default is a read-only preview. Pause edits during the cutover. Keep
 * the legacy fields until the backfill and its verification have passed.
 */

$mode = match ($extra) {
  [], ['--dry-run'] => 'preview',
  ['--apply'] => 'apply',
  ['--verify'] => 'verify',
  default => throw new InvalidArgumentException('Use --dry-run, --apply, or --verify after the Drush -- separator.'),
};

$bundles = [
  'node' => ['article', 'page', 'blog_writer'],
  'block_content' => ['basic'],
];

$field_manager = \Drupal::service('entity_field.manager');
foreach ($bundles as $entity_type => $bundle_names) {
  foreach ($bundle_names as $bundle) {
    $fields = $field_manager->getFieldDefinitions($entity_type, $bundle);
    if (($fields['body'] ?? NULL)?->getType() !== 'text_with_summary'
      || ($fields['field_body_text'] ?? NULL)?->getType() !== 'text_long') {
      throw new RuntimeException("Expected both Body fields on $entity_type.$bundle. Import the new field configuration before running this script.");
    }

    $source_storage = $fields['body']->getFieldStorageDefinition();
    $target_storage = $fields['field_body_text']->getFieldStorageDefinition();
    if ($source_storage->getCardinality() !== $target_storage->getCardinality()
      || $fields['body']->isTranslatable() !== $fields['field_body_text']->isTranslatable()
      || !$target_storage->isRevisionable()) {
      throw new RuntimeException("The Long text field on $entity_type.$bundle must support the same cardinality, translations, and revisions as Body.");
    }
  }
}

$lock = \Drupal::lock();
$lock_name = 'backfill_body_text';
if ($mode === 'apply' && !$lock->acquire($lock_name, 3600.0)) {
  throw new RuntimeException('Another Body backfill is running.');
}

try {
  $pending = scanBodyRevisions($bundles, FALSE);
  if ($mode === 'verify' && $pending > 0) {
    throw new RuntimeException("Verification found $pending revision translations waiting to be copied.");
  }
  if ($mode === 'apply' && $pending > 0) {
    scanBodyRevisions($bundles, TRUE);
    if (scanBodyRevisions($bundles, FALSE) !== 0) {
      throw new RuntimeException('Verification found Body text waiting to be copied.');
    }
  }
}
finally {
  if ($mode === 'apply') {
    $lock->release($lock_name);
  }
}

/**
 * Compares or copies each surviving revision, including non-default revisions.
 */
function scanBodyRevisions(array $bundles, bool $write): int {
  $manager = \Drupal::entityTypeManager();
  $pending = 0;
  $issue_count = 0;
  $issues = [];

  foreach ($bundles as $entity_type => $bundle_names) {
    $storage = $manager->getStorage($entity_type);
    $definition = $manager->getDefinition($entity_type);
    $revision_key = $definition->getKey('revision');
    $counts = array_fill_keys($bundle_names, ['revisions' => 0, 'pending' => 0]);
    $last_revision_id = 0;

    while (TRUE) {
      $revision_ids = array_keys($storage->getQuery()
        ->allRevisions()
        ->accessCheck(FALSE)
        ->condition($definition->getKey('bundle'), $bundle_names, 'IN')
        ->condition($revision_key, $last_revision_id, '>')
        ->sort($revision_key)
        ->range(0, 100)
        ->execute());
      if (!$revision_ids) {
        break;
      }
      $last_revision_id = (int) end($revision_ids);

      $revisions = $storage->loadMultipleRevisions($revision_ids);
      foreach ($revisions as $revision_id => $revision) {
        $bundle = $revision->bundle();
        $counts[$bundle]['revisions']++;
        $updates = [];
        $revision_has_issue = FALSE;

        foreach (array_keys($revision->getTranslationLanguages()) as $langcode) {
          $translation = $revision->getTranslation($langcode);
          if (!$translation->get('body')->getFieldDefinition()->isTranslatable() && !$translation->isDefaultTranslation()) {
            continue;
          }

          $source = $translation->get('body');
          $target = $translation->get('field_body_text');
          $values = bodyTextValues($source);
          $target_values = bodyTextValues($target);
          $has_summary = FALSE;
          foreach ($source as $item) {
            if (trim((string) $item->summary) !== '') {
              $has_summary = TRUE;
              break;
            }
          }

          if ($has_summary || ($values && $target_values && $target_values !== $values)) {
            $problem = $has_summary ? 'has a saved summary' : 'has different Long text content';
            $issue_count++;
            $revision_has_issue = TRUE;
            if (count($issues) < 20) {
              $issues[] = "$entity_type $bundle {$revision->id()}, revision $revision_id ($langcode) $problem.";
            }
            continue;
          }
          if ($values && !$target_values) {
            $updates[$langcode] = $values;
          }
        }

        $counts[$bundle]['pending'] += count($updates);
        $pending += count($updates);
        if ($write && $updates && !$revision_has_issue) {
          $original = clone $revision;
          if (!$revision->isDefaultRevision() && $revision->wasDefaultRevision()) {
            // Drupal expects the original ID to be the current default ID
            // when resaving a revision that used to be the default. Keep the
            // older revision's field values as the comparison baseline.
            $original->set($revision_key, $storage->load($revision->id())->getRevisionId());
          }
          $unmarked_languages = [];
          foreach (array_keys($revision->getTranslationLanguages()) as $langcode) {
            if ($revision->getTranslation($langcode)->isRevisionTranslationAffected() === NULL) {
              $unmarked_languages[] = $langcode;
            }
          }
          foreach ($updates as $langcode => $values) {
            $revision->getTranslation($langcode)->set('field_body_text', $values);
          }
          $revision->setNewRevision(FALSE);
          $revision->setSyncing(TRUE);
          $revision->setOriginal($original);
          $transaction = \Drupal::database()->startTransaction();
          try {
            $revision->save();
            if ($unmarked_languages) {
              // Core recalculates unset flags on a content change. Restore them
              // once the new field is already included in the saved revision.
              foreach ($unmarked_languages as $langcode) {
                $revision->getTranslation($langcode)->setRevisionTranslationAffected(NULL);
              }
              foreach ($updates as $langcode => $values) {
                $original->getTranslation($langcode)->set('field_body_text', $values);
              }
              $revision->setOriginal($original);
              $revision->save();
            }
            $transaction->commitOrRelease();
          }
          catch (\Throwable $error) {
            $transaction->rollBack();
            throw $error;
          }
        }
      }
    }

    foreach ($counts as $bundle => $count) {
      $label = $write ? 'copied' : 'pending';
      printf("%s.%s: %d revisions checked, %d translations %s.\n",
        $entity_type, $bundle, $count['revisions'], $count['pending'], $label);
    }
  }

  if ($issues) {
    throw new RuntimeException("Found $issue_count issues. Resolve them before removing legacy Body.\n" . implode("\n", $issues));
  }

  return $pending;
}

/**
 * Extracts the stored properties shared by both formatted text field types.
 */
function bodyTextValues(FieldItemListInterface $field): array {
  $values = [];
  foreach ($field as $item) {
    if ($item->value !== NULL && $item->value !== '') {
      $values[] = ['value' => (string) $item->value, 'format' => $item->format];
    }
  }
  return $values;
}
