import React from 'react';
import {StyleSheet, Text, View} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {StatusView} from '../src/components/ui/PremiumUI';
import {CertificateArtifactPreview} from '../src/screens/Profile/certificates/CertificateArtifactPreview';

let mockPendingCourse = false;
let mockHasPendingRow = false;
const mockRefreshStatus = jest.fn();
const mockReadInventory = jest.fn();
let mockLargeText = false;
let mockHasDownloads = true;
let mockCancelDownload: jest.Mock | undefined;
const mockCloseCertificate = jest.fn();
const mockOpenCertificate = jest.fn();
const mockSaveCertificate = jest.fn();
const mockShareCertificate = jest.fn();

let mockQrDestination: {
  type: 'portfolio' | 'certificate';
  url: string;
  title: string;
  hint: string;
} | null = {
  type: 'portfolio',
  url: 'https://rokn.app/@rokn-aaaaaaaaaaaaaaaaaaaaaaaa',
  title: 'شاهد الأعمال',
  hint: 'امسح الرمز لعرضها',
};

jest.mock('@react-navigation/native', () => ({
  useNavigation: () => ({navigate: jest.fn()}),
}));
jest.mock('react-native-safe-area-context', () => ({
  useSafeAreaInsets: () => ({top: 0, right: 0, bottom: 34, left: 0}),
}));
jest.mock('../src/constants/designSystem', () => ({
  ...jest.requireActual('../src/constants/designSystem'),
  useResponsiveLayout: () => ({contentWidth: 360, largeText: mockLargeText}),
}));
jest.mock('../src/hooks/useReducedMotion', () => ({
  useReducedMotion: () => true,
}));
jest.mock('../src/components/touchables/Button', () => () => null);
jest.mock('../src/components/FullTrackUpgradeSheet', () => () => null);
jest.mock('../src/components/ui/PremiumUI', () => ({
  MetaPill: () => null,
  SectionHeading: () => null,
  StatusView: () => null,
}));
jest.mock(
  '../src/screens/Profile/certificates/CertificateArtifactPreview',
  () => ({CertificateArtifactPreview: () => null}),
);
jest.mock(
  '../src/components/ui/QRCode',
  () =>
    ({
      value,
      accessibilityLabel,
    }: {
      value: string;
      accessibilityLabel: string;
    }) => {
      const ReactModule = require('react') as typeof React;
      const {View: NativeView} = require('react-native');
      return ReactModule.createElement(NativeView, {
        testID: `qr:${value}`,
        accessibilityLabel,
      });
    },
);
jest.mock(
  '../src/screens/Profile/certificates/useCertificatesController',
  () => ({
    useCertificatesController: () => ({
      activeCertificateQrDestination: mockQrDestination,
      activeCourseTitle: 'كورس تجريبي',
      activeCredential: '11111111-1111-4111-8111-111111111111',
      certificatePending: mockPendingCourse,
      mutationReady: true,
      refreshCertificateStatus: mockRefreshStatus,
      unavailableCertificateCount: 0,
      certificates: mockHasPendingRow ? [{publicId: 'cert-52', courseId: '52', courseName: 'التصميم', status: 'pending'}] : [],
      closeIssueCertificate: jest.fn(),
      closeSelectedCertificate: mockCloseCertificate,
      confirmIssueCertificate: jest.fn(),
      grantCourses: [],
      identityOwned: true,
      issueCourse: null,
      issueName: '',
      issuing: false,
      loadCertificates: mockReadInventory,
      loadError: '',
      loading: false,
      openCertificate: mockOpenCertificate,
      openIssueCertificate: jest.fn(),
      readyCourses: [],
      canRetryCertificate: jest.fn(() => false),
      retryPendingCertificate: jest.fn(),
      saveCertificate: mockSaveCertificate,
      cancelCertificateDownload: mockCancelDownload,
      selectCertificate: jest.fn(),
      selectedCertificate: {
        publicId: '11111111-1111-4111-8111-111111111111',
        courseId: '52',
        verificationUrl:
          'https://rokn.app/c/11111111-1111-4111-8111-111111111111',
        certificateUrl: mockHasDownloads
          ? 'https://rokn.app/c/11111111-1111-4111-8111-111111111111/artifact'
          : '',
        certificatePdfUrl: mockHasDownloads
          ? 'https://rokn.app/c/11111111-1111-4111-8111-111111111111/download'
          : '',
        qrDestination: mockQrDestination,
      },
      selectedGrantCourse: null,
      selectGrantCourse: jest.fn(),
      setIssueName: jest.fn(),
      shareCertificate: mockShareCertificate,
      serverSession: true,
    }),
  }),
);

import Certificates from '../src/screens/Profile/Certificates';

const certificateActions = (renderer: TestRenderer.ReactTestRenderer) =>
  renderer.root.findAll(
    node =>
      node.props?.accessibilityRole === 'button' &&
      typeof node.props.onPress === 'function',
  );

describe('certificate QR destination', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    mockPendingCourse = false;
    mockHasPendingRow = false;
    mockLargeText = false;
    mockHasDownloads = true;
    mockCancelDownload = undefined;
    mockQrDestination = {
      type: 'portfolio',
      url: 'https://rokn.app/@rokn-aaaaaaaaaaaaaaaaaaaaaaaa',
      title: 'شاهد الأعمال',
      hint: 'امسح الرمز لعرضها',
    };
  });

  it('shows a pending issue and refreshes only its course once the row is available', async () => {
    mockPendingCourse = true;
    let view!: TestRenderer.ReactTestRenderer;
    await act(async () => { view = TestRenderer.create(<Certificates />); });
    try {
      const notice = view.root.findAllByType(StatusView).find(item => item.props.title === 'شهادتك قيد التجهيز');
      expect(notice?.props.actionLabel).toBe('تحديث الحالة');
      await act(async () => notice!.props.onAction());
      expect(mockReadInventory).toHaveBeenCalledTimes(1);
      mockHasPendingRow = true;
      await act(async () => view.update(<Certificates />));
      const card = certificateActions(view).find(item => item.props.accessibilityLabel === 'تحديث حالة شهادة التصميم');
      await act(async () => card!.props.onPress());
      expect(mockRefreshStatus).toHaveBeenCalledWith('52');
      expect(mockReadInventory).toHaveBeenCalledTimes(1);
    } finally {
      await act(async () => view.unmount());
    }
  });

  it.each([
    [
      'portfolio',
      'https://rokn.app/@rokn-aaaaaaaaaaaaaaaaaaaaaaaa',
      'شاهد الأعمال',
    ],
    [
      'certificate',
      'https://rokn.app/c/11111111-1111-4111-8111-111111111111',
      'تحقق من الشهادة',
    ],
  ] as const)(
    'renders the %s destination supplied by the API',
    async (type, url, title) => {
      mockQrDestination = {
        type,
        url,
        title,
        hint:
          type === 'portfolio'
            ? 'امسح الرمز لعرضها'
            : 'امسح الرمز لعرض بياناتها',
      };
      let renderer!: TestRenderer.ReactTestRenderer;
      await act(async () => {
        renderer = TestRenderer.create(<Certificates />);
      });

      expect(
        renderer.root.findByType(CertificateArtifactPreview).props
          .certificateUrl,
      ).toBe(
        'https://rokn.app/c/11111111-1111-4111-8111-111111111111/artifact',
      );
      expect(renderer.root.findAllByProps({testID: `qr:${url}`})).toHaveLength(
        0,
      );
      const visibleCopy = renderer.root
        .findAllByType(Text)
        .map(node => JSON.stringify(node.props.children))
        .join('\n');
      expect(visibleCopy).not.toContain(url);
      expect(visibleCopy).not.toContain(mockQrDestination.hint);
      expect(visibleCopy).not.toContain('قابلة للتحقق والمشاركة');
      expect(visibleCopy).not.toContain('شهادة موثقة من ركن');
      expect(visibleCopy).not.toContain('11111111-1111-4111-8111-111111111111');

      await act(async () => renderer.unmount());
    },
  );

  it('keeps sharing primary and all certificate actions connected', async () => {
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Certificates />);
    });
    const actions = certificateActions(renderer);
    const action = (label: string) => {
      const found = actions.find(
        node => node.props.accessibilityLabel === label,
      );
      if (!found) throw new Error(`Missing certificate action: ${label}`);
      return found;
    };
    const share = action('مشاركة رابط الشهادة');
    const save = action('حفظ الشهادة');
    const close = action('إغلاق تفاصيل الشهادة');
    expect(
      actions.some(
        node => node.props.accessibilityLabel === 'التحقق من الشهادة',
      ),
    ).toBe(false);
    for (const node of [share, save])
      expect(
        StyleSheet.flatten(node.props.style).minHeight,
      ).toBeGreaterThanOrEqual(48);
    expect(actions.indexOf(share)).toBeLessThan(actions.indexOf(save));

    await act(async () => {
      share.props.onPress();
      save.props.onPress();
      close.props.onPress();
    });
    expect(mockShareCertificate).toHaveBeenCalledTimes(1);
    expect(mockSaveCertificate).toHaveBeenCalledTimes(1);
    expect(mockOpenCertificate).not.toHaveBeenCalled();
    expect(mockCloseCertificate).toHaveBeenCalledTimes(1);
    const detailModal = renderer.root.findAll(
      node =>
        node.props.visible === true &&
        typeof node.props.onRequestClose === 'function',
    )[0];
    await act(async () => detailModal!.props.onRequestClose());
    expect(mockCloseCertificate).toHaveBeenCalledTimes(2);
    await act(async () => renderer.unmount());
  });

  it('wires the verification fallback and gives the Profile modal only one bottom inset', async () => {
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Certificates />);
    });
    const preview = renderer.root.findAllByType(CertificateArtifactPreview)[0];
    expect(preview.props.onReload).toBeUndefined();
    await act(async () => preview.props.onOpenVerification());
    expect(mockOpenCertificate).toHaveBeenCalledTimes(1);
    const insetOwners = renderer.root
      .findAllByType(View)
      .filter(node => StyleSheet.flatten(node.props.style)?.paddingBottom === 34);
    expect(insetOwners).toHaveLength(1);
    await act(async () => renderer.unmount());
  });

  it('replaces save with cancellation while a download is active', async () => {
    mockCancelDownload = jest.fn();
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Certificates />);
    });
    const actions = certificateActions(renderer);
    expect(
      actions.some(node => node.props.accessibilityLabel === 'حفظ الشهادة'),
    ).toBe(false);
    const cancel = actions.find(
      node => node.props.accessibilityLabel === 'إلغاء تنزيل شهادة كورس تجريبي',
    );
    expect(cancel).toBeDefined();
    await act(async () => cancel!.props.onPress());
    expect(mockCancelDownload).toHaveBeenCalledTimes(1);
    expect(mockSaveCertificate).not.toHaveBeenCalled();
    await act(async () => renderer.unmount());
  });

  it('omits saving when no artifact can be downloaded without hiding share or verification', async () => {
    mockHasDownloads = false;
    mockQrDestination = null;
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Certificates />);
    });
    const actions = certificateActions(renderer);
    const labels = actions.map(node => node.props.accessibilityLabel);
    expect(labels).not.toContain('حفظ الشهادة');
    expect(labels).toContain('مشاركة رابط الشهادة');
    expect(labels).not.toContain('التحقق من الشهادة');
    expect(
      renderer.root.findAll(
        node =>
          typeof node.props.testID === 'string' &&
          node.props.testID.startsWith('qr:'),
      ),
    ).toHaveLength(0);
    await act(async () => renderer.unmount());
  });

  it('stacks secondary actions for large text without truncating labels', async () => {
    mockLargeText = true;
    let renderer!: TestRenderer.ReactTestRenderer;
    await act(async () => {
      renderer = TestRenderer.create(<Certificates />);
    });
    const actions = certificateActions(renderer);
    ['حفظ الشهادة', 'مشاركة رابط الشهادة'].forEach(label => {
      const action = actions.find(
        node => node.props.accessibilityLabel === label,
      )!;
      expect(StyleSheet.flatten(action.parent!.props.style).flexWrap).toBe(
        'wrap',
      );
      const text = action.findByType(Text);
      expect(text.props.numberOfLines).toBeUndefined();
      expect(text.props.allowFontScaling).not.toBe(false);
    });
    await act(async () => renderer.unmount());
  });
});
