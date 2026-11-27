import {act, type ReactTestRenderer} from 'react-test-renderer';

/** Send the iOS host-view event that opens or closes the paid player. */
export const reportIosVideoCapture = (
  renderer: ReactTestRenderer,
  captured = false,
) => {
  const coverTag: string = 'RoknVideoCaptureCover';
  const cover = renderer.root.find(node => node.type === coverTag);
  return act(async () => {
    cover.props.onCaptureChange({nativeEvent: {captured}});
  });
};
