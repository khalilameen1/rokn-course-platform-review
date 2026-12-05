package com.rokn.reminders

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

class ReminderBootReceiver : BroadcastReceiver() {
  override fun onReceive(context: Context, intent: Intent) {
    if (
      intent.action != Intent.ACTION_BOOT_COMPLETED &&
      intent.action != Intent.ACTION_MY_PACKAGE_REPLACED
    ) return

    val now = System.currentTimeMillis()
    ReminderScheduleStore.all(context).forEach { reminder ->
      if (reminder.triggerAt <= now) {
        ReminderScheduleStore.remove(context, reminder.id)
        return@forEach
      }
      reminder.schedule(context)
    }
  }
}
