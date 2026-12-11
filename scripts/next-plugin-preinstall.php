<?php
// Migrate only while the original plugin is registered; next updates skip this.
if (is_file('/var/log/plugins/community.applications.plg')) {
  $settings = '/boot/config/plugins/community.applications';
  $backup = '/boot/config/plugins/community.applications-next';
  $copiedSettings = is_dir($settings);
  if ($copiedSettings) {
    if (!is_dir($backup) && !@mkdir($backup, 0777, true)) {
      echo "Unable to create the Community Applications settings backup.\n";
      exit(1);
    }
    @exec('cp -a '.escapeshellarg($settings.'/.').' '.escapeshellarg($backup.'/'), $copyOutput, $copyStatus);
    if ($copyStatus !== 0) {
      echo "Unable to back up Community Applications settings; original plugin retained.\n";
      exit(1);
    }
  }
  @exec('/usr/local/emhttp/plugins/dynamix.plugin.manager/scripts/plugin remove community.applications.plg', $removeOutput, $removeStatus);
  echo implode("\n", $removeOutput)."\n";
  // CA still uses its original settings path. Removal deletes it, so restore it.
  if ($copiedSettings) {
    if (!is_dir($settings) && !@mkdir($settings, 0777, true)) {
      echo "Unable to restore settings; backup remains in $backup.\n";
      exit(1);
    }
    @exec('cp -a '.escapeshellarg($backup.'/.').' '.escapeshellarg($settings.'/'), $restoreOutput, $restoreStatus);
    if ($restoreStatus !== 0) {
      echo "Unable to restore settings; backup remains in $backup.\n";
      exit(1);
    }
  }
  if ($removeStatus !== 0) {
    echo "Unable to remove the original Community Applications plugin.\n";
    exit(1);
  }
}
