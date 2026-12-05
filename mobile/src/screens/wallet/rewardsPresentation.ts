import type {CoinTask} from '../../services/roknApi';

// Registration is credited by authentication, never by a task button.
export const learnerRewardTasks = (tasks: CoinTask[]) =>
  tasks.filter(task => !['register', 'welcome_bonus'].includes(task.actionKey));

export const isTimedTaskPending = (task: CoinTask) =>
  task.status === 'started' && task.actionKey !== 'link_whatsapp';

export const rewardTaskTitle = (task: CoinTask) => task.title;
