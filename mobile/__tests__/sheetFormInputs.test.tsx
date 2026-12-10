import React from 'react';
import {TextInput} from 'react-native';
import TestRenderer, {act} from 'react-test-renderer';
import {BottomSheetTextInput} from '@gorhom/bottom-sheet';
import {CertificateNameForm} from '../src/screens/Profile/certificates/CertificateContent';
import {PortfolioChipEditor} from '../src/screens/Profile/gallery/PortfolioChipEditor';
import Button from '../src/components/touchables/Button';

jest.mock('react-native-linear-gradient', () => 'LinearGradient');

describe('sheet form input bindings', () => {
  let renderer: TestRenderer.ReactTestRenderer;
  afterEach(() => act(() => renderer?.unmount()));

  it.each(['course', 'profile'] as const)(
    'retains the certificate name and issue action in the %s entry',
    entry => {
      const controller: React.ComponentProps<
        typeof CertificateNameForm
      >['controller'] = {
        loadError: '',
        loading: false,
        mutationReady: true,
        loadCertificates: jest.fn(),
        issueCourse: null,
        issueName: 'أحمد حسن علي',
        issueReady: true,
        issuing: false,
        setIssueName: jest.fn(),
        confirmIssueCertificate: jest.fn(),
      };
      const render = () => (
        <CertificateNameForm
          controller={controller}
          onCancel={jest.fn()}
          inCourse={entry === 'course'}
          inputComponent={
            entry === 'profile' ? BottomSheetTextInput : undefined
          }
        />
      );
      act(() => {
        renderer = TestRenderer.create(render());
      });
      const input = () =>
        renderer.root.findAll(
          node =>
            node.props.accessibilityLabel === 'اكتب اسمك الثلاثي بالعربي' &&
            typeof node.props.onChangeText === 'function',
        )[0];
      act(() => input().props.onChangeText('خليل أمين حسن'));
      expect(controller.setIssueName).toHaveBeenCalledWith('خليل أمين حسن');
      controller.issueName = 'خليل أمين حسن';
      act(() => renderer.update(render()));
      expect(input().props.value).toBe('خليل أمين حسن');
      act(() => renderer.root.findByType(Button).props.onPress());
      expect(controller.confirmIssueCertificate).toHaveBeenCalledTimes(1);
      controller.issuing = true;
      act(() => renderer.update(render()));
      expect(input().props.editable).toBe(false);
    },
  );

  it('keeps tool entry and submit bound to the portfolio editor', () => {
    const onChangeInput = jest.fn();
    const onAdd = jest.fn();
    act(() => {
      renderer = TestRenderer.create(
        <PortfolioChipEditor
          chips={[]}
          disabled={false}
          input="Photoshop"
          label="الأدوات"
          addLabel="إضافة أداة"
          placeholder="اسم الأداة"
          onAdd={onAdd}
          onChangeInput={onChangeInput}
          onRemove={jest.fn()}
        />,
      );
    });
    const input = renderer.root.findByType(TextInput);
    act(() => input.props.onChangeText('Illustrator'));
    expect(onChangeInput).toHaveBeenCalledWith('Illustrator');
    act(() => input.props.onSubmitEditing());
    expect(onAdd).toHaveBeenCalledTimes(1);
  });
});
