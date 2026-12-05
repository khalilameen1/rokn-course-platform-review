import RNFS from 'react-native-fs';
import AsyncStorage from '@react-native-async-storage/async-storage';

const metadataKey = '@chat_file_cache_metadata';

// Only older installations wrote attachments to this private cache.
export const cleanupOldFiles = async (): Promise<void> => {
  const directory = RNFS.CachesDirectoryPath + '/rokn_chat';
  try {
    if (await RNFS.exists(directory)) await RNFS.unlink(directory);
  } finally {
    await AsyncStorage.multiRemove([metadataKey, metadataKey + ':corrupt']);
  }
};

export const clearTransientChatCache = async (
  options: {accountBoundary?: boolean} = {},
): Promise<void> => {
  const quiescers = [
    import('../components/VideoPlayer/courseChat/persistence')
      .then(module => module.quiesceCourseChatPersistence())
      .catch(() => undefined),
  ];
  if (options.accountBoundary) {
    quiescers.push(
      import('../components/VideoPlayer/attachmentActions')
        .then(module => module.quiescePrivateAttachmentDownloads())
        .catch(() => undefined),
    );
  }
  await Promise.all(quiescers);
  await cleanupOldFiles().catch(() => undefined);
};
