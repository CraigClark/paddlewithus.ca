<?php

declare(strict_types=1);

namespace Drupal\picc_attendance;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Entity-level access control for PICC Attendance records.
 *
 * This handler only gates baseline permissions. Time-window enforcement
 * for coach-facing writes lives in AttendanceAccessChecker and runs at
 * the route level before the forms are reached.
 *
 * @see \Drupal\picc_attendance\Service\AttendanceAccessChecker
 */
class AttendanceAccessControlHandler extends EntityAccessControlHandler {

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account) {
    switch ($operation) {
      case 'view':
        // Coaches see today's records on the attendance screen, which
        // doesn't use entity access. Viewing a single record page is
        // limited to people who can read the history, so a coach can't
        // read past records (pickup names, notes) by changing the id.
        return AccessResult::allowedIfHasPermissions(
          $account,
          ['administer picc attendance', 'view picc attendance history'],
          'OR'
        );

      case 'update':
        // Only admins can edit a record through the generic admin form.
        // Coaches change records through the check-in, check-out and
        // reset forms. Those routes use AttendanceAccessChecker, which
        // enforces the time window, and don't depend on this grant.
        // Granting update here would let a coach rewrite any past
        // record at /admin/people/attendance/{id}/edit.
        return AccessResult::allowedIfHasPermission($account, 'administer picc attendance');

      case 'delete':
        return AccessResult::allowedIfHasPermission($account, 'administer picc attendance');
    }

    return AccessResult::neutral();
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL) {
    return AccessResult::allowedIfHasPermissions(
      $account,
      ['administer picc attendance', 'record picc attendance'],
      'OR'
    );
  }

}
