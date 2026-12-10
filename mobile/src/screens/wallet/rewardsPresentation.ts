import type {CoinTask} from '../../services/roknApi';

export const isTimedTaskPending = (task: CoinTask) =>
  task.status === 'started' && task.actionKey !== 'link_whatsapp';

export const rewardTaskTitle = (task: CoinTask) => task.title;
