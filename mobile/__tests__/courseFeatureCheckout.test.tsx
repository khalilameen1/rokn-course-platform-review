import React from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import FullTrackUpgradeSheet from '../src/components/FullTrackUpgradeSheet';
import CourseSubscriptionSheet from '../src/components/CourseSubscriptionSheet';
import {
  getCourseDetails,
  getFullTrackUpgradeQuote,
  hasSession,
} from '../src/services/roknApi';

jest.mock('../src/components/CourseSubscriptionSheet', () => () => null);
jest.mock('../src/services/accountStorage', () => ({
  captureAccountSessionBoundary: async () => ({}),
  assertAccountSessionBoundary: jest.fn(),
}));
jest.mock('../src/services/roknApi', () => ({
  getCourseDetails: jest.fn(),
  getFullTrackUpgradeQuote: jest.fn(),
  hasSession: jest.fn(),
}));
const details = {
  title: 'مونتاج',
  projectCount: 1,
  publishedRevision: 2,
  accessPlans: [
    {
      code: 'basic',
      projectsEnabled: false,
      chatEnabled: false,
      chatMessageLimit: 0,
    },
    {
      code: 'guided',
      projectsEnabled: true,
      chatEnabled: true,
      chatMessageLimit: 50,
    },
    {
      code: 'mentor',
      projectsEnabled: true,
      chatEnabled: true,
      chatMessageLimit: 150,
    },
  ],
};
beforeEach(() => {
  jest.clearAllMocks();
  (getCourseDetails as jest.Mock).mockResolvedValue(details);
});
it.each([
  [false, 'chat'],
  [true, 'chat'],
  [false, 'project_submission'],
  [true, 'project_submission'],
] as const)(
  'offers first subscriptions when signed in is %s for %s',
  async (signedIn, feature) => {
    (hasSession as jest.Mock).mockResolvedValue(signedIn);
    const login = jest.fn();
    let tree!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      tree = TestRenderer.create(
        <FullTrackUpgradeSheet
          visible
          firstPurchase
          courseId="7"
          courseTitle="مونتاج"
          requiredFeature={feature}
          onClose={jest.fn()}
          onGuestCheckout={login}
        />,
      );
    });
    const sheet = () => tree.root.findByType(CourseSubscriptionSheet).props;
    expect(sheet().mode).toBe('purchase');
    expect(sheet().plans.map((p: {code: string}) => p.code)).toEqual([
      'guided',
      'mentor',
    ]);
    expect(login).not.toHaveBeenCalled();
    expect(getFullTrackUpgradeQuote).not.toHaveBeenCalled();
    if (!signedIn) {
      await act(async () => sheet().onSelectPlan(details.accessPlans[2]));
      sheet().onSignInToBuy();
      expect(login).toHaveBeenCalledWith('mentor');
    } else expect(sheet().onSignInToBuy).toBeUndefined();
    await act(async () => tree.unmount());
  },
);
it('uses only offers approved by the upgrade quote for project submission', async () => {
  (getFullTrackUpgradeQuote as jest.Mock).mockResolvedValue({
    upgradeAvailable: true,
    availablePlanCodes: ['mentor'],
  });
  let tree!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    tree = TestRenderer.create(
      <FullTrackUpgradeSheet
        visible
        courseId="7"
        courseTitle="مونتاج"
        requiredFeature="project_submission"
        onClose={jest.fn()}
      />,
    );
  });
  const sheet = tree.root.findByType(CourseSubscriptionSheet).props;
  expect(getFullTrackUpgradeQuote).toHaveBeenCalledWith('7', {
    requiredFeature: 'project_submission',
  });
  expect(sheet.mode).toBe('upgrade');
  expect(sheet.selectedPlan.code).toBe('mentor');
  expect(sheet.plans).toHaveLength(1);
  await act(async () => tree.unmount());
});

it('does not offer a chat-disabled plan merely because it carries a message allowance', async () => {
  (hasSession as jest.Mock).mockResolvedValue(true);
  (getCourseDetails as jest.Mock).mockResolvedValue({
    ...details,
    accessPlans: details.accessPlans.map(plan =>
      plan.code === 'guided' ? {...plan, chatEnabled: false} : plan,
    ),
  });
  let tree!: TestRenderer.ReactTestRenderer;
  await act(async () => {
    tree = TestRenderer.create(
      <FullTrackUpgradeSheet
        visible
        firstPurchase
        courseId="7"
        courseTitle="مونتاج"
        requiredFeature="chat"
        onClose={jest.fn()}
      />,
    );
  });
  const sheet = tree.root.findByType(CourseSubscriptionSheet).props;
  expect(sheet.plans.map((plan: {code: string}) => plan.code)).toEqual([
    'mentor',
  ]);
  expect(sheet.requiredFeature).toBe('chat');
  expect(getFullTrackUpgradeQuote).not.toHaveBeenCalled();
  await act(async () => tree.unmount());
});
