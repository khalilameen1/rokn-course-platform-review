import AsyncStorage from '@react-native-async-storage/async-storage';
import {deleteRemoteAccount} from '../src/services/accountDeletion';

const mockPost = jest.fn();
const mockGet = jest.fn();

jest.mock('../src/constants/api', () => ({
  publicRequest: {
    post: (...args: unknown[]) => mockPost(...args),
    get: (...args: unknown[]) => mockGet(...args),
  },
}));

describe('account deletion receipt recovery', () => {
  beforeEach(async () => {
    mockPost.mockReset();
    mockGet.mockReset();
    await AsyncStorage.clear();
  });

  it('reads the committed outcome without replaying a destructive request', async () => {
    mockPost.mockRejectedValueOnce(new Error('Network Error'));
    mockGet.mockResolvedValueOnce({
      data: {success: true, data: {deletion_committed: true}},
    });

    await expect(
      deleteRemoteAccount('reauth-token', 'user-1'),
    ).resolves.toEqual({
      cleanupPending: true,
    });
    expect(mockPost).toHaveBeenCalledTimes(1);
    expect(mockGet).toHaveBeenCalledTimes(1);
    expect(mockGet).toHaveBeenCalledWith(
      'account-deletion/receipt',
      expect.objectContaining({
        headers: {Authorization: 'Bearer reauth-token', 'X-Deletion-Recovery': expect.any(String)},
        skipPersistedSessionInvalidation: true,
      }),
    );
  });

  it('preserves uncertainty if the server has no confirmation yet', async () => {
    const failure = new Error('Network Error');
    mockPost.mockRejectedValueOnce(failure);
    mockGet.mockRejectedValueOnce({response: {status: 404}});

    await expect(deleteRemoteAccount('reauth-token', 'user-1')).rejects.toBe(
      failure,
    );
    expect(mockPost).toHaveBeenCalledTimes(1);
    expect(mockGet).toHaveBeenCalledTimes(1);
  });

  it.each(['apple_revocation_unavailable', 'account_deletion_unavailable'])('clears the receipt marker on %s', async code => {
    const failure = {
      response: {status: 503, data: {code}},
    };
    mockPost.mockRejectedValueOnce(failure);

    await expect(deleteRemoteAccount('reauth-token', 'user-1')).rejects.toBe(
      failure,
    );
    expect(mockGet).not.toHaveBeenCalled();
    expect(await AsyncStorage.getAllKeys()).toEqual([]);
  });
});
