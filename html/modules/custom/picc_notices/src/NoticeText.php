<?php

namespace Drupal\picc_notices;

/**
 * Picks the language and fills in the placeholders of a notice.
 *
 * No Drupal services, so it can be unit tested.
 */
class NoticeText {

  /**
   * The placeholders people can type, and what each one means.
   */
  const PLACEHOLDERS = [
    '{children}' => 'The first names of the family\'s children in the session.',
    '{program}' => 'The program name.',
    '{session}' => 'The session name.',
    '{start_date}' => 'The first day of the session.',
    '{end_date}' => 'The last day of the session.',
    '{location}' => 'Where the program meets.',
    '{schedule}' => 'The program schedule.',
    '{what_to_bring}' => 'What to bring.',
    '{contact_email}' => 'The club contact email.',
  ];

  /**
   * Picks French only when the family prefers it and both French texts exist.
   *
   * A French subject with an empty French message, or the other way round,
   * would send half a translation, so English is used.
   */
  public static function language(?string $preferred, string $subject_fr, string $body_fr): string {
    if ($preferred === 'fr' && trim($subject_fr) !== '' && trim(strip_tags($body_fr)) !== '') {
      return 'fr';
    }
    return 'en';
  }

  /**
   * Replaces the placeholders.
   *
   * @param string $text
   *   The subject or message.
   * @param array $values
   *   Placeholder => value. Values are plain text.
   * @param bool $html
   *   TRUE for the message: values are escaped and line breaks kept.
   */
  public static function replace(string $text, array $values, bool $html): string {
    $replacements = [];
    foreach (array_keys(self::PLACEHOLDERS) as $placeholder) {
      $value = (string) ($values[$placeholder] ?? '');
      if ($html) {
        $value = nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'), FALSE);
      }
      $replacements[$placeholder] = $value;
    }
    return strtr($text, $replacements);
  }

  /**
   * Joins names into "A", "A and B" or "A, B and C".
   */
  public static function names(array $names, string $langcode): string {
    $names = array_values(array_unique(array_filter(array_map('trim', $names))));
    $and = $langcode === 'fr' ? ' et ' : ' and ';
    if (count($names) < 2) {
      return $names[0] ?? '';
    }
    $last = array_pop($names);
    return implode(', ', $names) . $and . $last;
  }

  /**
   * How many notice emails can go out now.
   *
   * @param int $per_run
   *   Most notices for one run.
   * @param int $notice_cap
   *   Most notices in an hour.
   * @param int $ceiling
   *   Most emails of any kind in an hour. Receipts and waivers count too,
   *   so notices wait when registrations are busy.
   * @param int $notices_last_hour
   *   Notices sent in the last 60 minutes.
   * @param int $all_last_hour
   *   All site emails sent in the last 60 minutes, notices included.
   */
  public static function budget(int $per_run, int $notice_cap, int $ceiling, int $notices_last_hour, int $all_last_hour): int {
    return max(0, min($per_run, $notice_cap - $notices_last_hour, $ceiling - $all_last_hour));
  }

  /**
   * Roughly how many minutes until the last of $count emails goes out.
   *
   * @param int $count
   *   Emails waiting, including the new ones.
   * @param int $notice_cap
   *   Most notices in an hour.
   */
  public static function minutes(int $count, int $notice_cap): int {
    if ($count <= 0) {
      return 0;
    }
    if ($notice_cap <= 0) {
      return PHP_INT_MAX;
    }
    // The sender runs every 15 minutes, so the first ones can wait that long.
    return (int) (ceil($count / $notice_cap * 60) + 15);
  }

}
