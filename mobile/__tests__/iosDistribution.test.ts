jest.mock('react-native', () => ({Platform: {OS: 'ios'}}));

it('uses the App Store for an iOS installation without explicit distribution configuration', () => {
  const channel = process.env.EXPO_PUBLIC_DISTRIBUTION_CHANNEL;
  delete process.env.EXPO_PUBLIC_DISTRIBUTION_CHANNEL;
  try {
    jest.isolateModules(() => {
      const distribution = require('../src/constants/distribution');
      expect(distribution.DISTRIBUTION_CHANNEL).toBe('appstore');
      expect(distribution.CAN_START_EXTERNAL_CHECKOUT).toBe(false);
    });
  } finally {
    if (channel !== undefined)
      process.env.EXPO_PUBLIC_DISTRIBUTION_CHANNEL = channel;
  }
});
