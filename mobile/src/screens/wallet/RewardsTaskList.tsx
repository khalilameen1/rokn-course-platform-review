import React from 'react';
import {ActivityIndicator, Pressable, Text, View} from 'react-native';
import {Disclosure} from '../../components/ui/Disclosure';
import {
  formatArabicDisplayText,
  formatArabicNumber,
} from '../../constants/arabicFormatting';
import {Palette} from '../../constants/designSystem';
import TaskBrandIcon from '../../components/ui/TaskBrandIcon';
import RoknCoin from '../../components/ui/RoknCoin';
import type {WalletController} from './useWalletController';
import {rewardTaskTitle} from './rewardsPresentation';
import {walletStyles as styles} from './walletStyles';

export const RewardsTaskList = ({
  controller,
  stacked,
}: {
  controller: WalletController;
  stacked: boolean;
}) => {
  const {
    displayedTasks,
    tasksStatus,
    taskLoadingIds,
    handleTask,
    taskActionLabel,
    refreshWallet,
  } = controller;
  const active = displayedTasks.filter(task => task.status !== 'claimed');
  const completed = displayedTasks.filter(task => task.status === 'claimed');
  return (
    <View style={styles.tasksCard}>
      <Text accessibilityRole="header" style={styles.rewardsSectionTitle}>
        اكسب عملات
      </Text>
      {active.map(task => {
        const busy = taskLoadingIds.includes(task.id);
        const disabled =
          (tasksStatus !== 'ready' && tasksStatus !== 'error') ||
          busy ||
          controller.isTaskWaiting(task);
        return (
          <View key={task.id} style={styles.rewardTaskDivider}>
            <View style={[styles.taskRow, stacked && styles.taskRowStacked]}>
              <View style={styles.taskMain}>
                <View style={styles.taskIcon}>
                  <TaskBrandIcon value={task.actionKey} plain />
                </View>
                <View style={styles.taskCopy}>
                  <Text style={styles.taskTitle}>
                    {formatArabicDisplayText(rewardTaskTitle(task))}
                  </Text>
                  <View style={styles.taskReward}>
                    <Text style={styles.rewardAmount}>
                      {`\u2066+ ${formatArabicNumber(task.reward)}\u2069`}
                    </Text>
                    <RoknCoin size={18} />
                  </View>
                </View>
              </View>
              <Pressable
                accessibilityRole="button"
                accessibilityLabel={`${taskActionLabel(task)} ${rewardTaskTitle(
                  task,
                )}`}
                accessibilityState={{busy, disabled}}
                disabled={disabled}
                onPress={() => void handleTask(task)}
                style={({pressed}) => [
                  styles.taskAction,
                  stacked && styles.taskActionStacked,
                  disabled && styles.taskActionDone,
                  pressed && styles.pressed,
                ]}>
                {busy ? (
                  <ActivityIndicator color={Palette.text} size="small" />
                ) : (
                  <Text style={styles.taskActionLabel}>
                    {taskActionLabel(task)}
                  </Text>
                )}
              </Pressable>
            </View>
          </View>
        );
      })}
      {!active.length && (
        <Text style={styles.remoteNote}>
          {tasksStatus === 'loading' || tasksStatus === 'idle'
            ? 'جارٍ تحميل المهام'
            : tasksStatus === 'error'
            ? 'تعذّر تحميل المهام'
            : 'لا توجد مهام جديدة حاليًا'}
        </Text>
      )}
      {tasksStatus === 'error' && (
        <Pressable
          accessibilityRole="button"
          onPress={() => void refreshWallet()}
          style={styles.inlineRetry}>
          {!!active.length && (
            <Text style={styles.apiError}>تعذّر تحديث المهام</Text>
          )}
          <Text style={styles.retryLabel}>إعادة المحاولة</Text>
        </Pressable>
      )}
      {!!completed.length && (
        <Disclosure
          title="المهام المكتملة"
          accessibilityLabel="المهام المكتملة"
          titleStyle={styles.rulesLinkLabel}
          style={styles.disclosure}>
          {completed.map(task => (
              <View key={task.id} style={styles.completedTask}>
                <Text style={styles.completedTaskTitle}>
                  {formatArabicDisplayText(rewardTaskTitle(task))}
                </Text>
              </View>
            ))}
        </Disclosure>
      )}
    </View>
  );
};
