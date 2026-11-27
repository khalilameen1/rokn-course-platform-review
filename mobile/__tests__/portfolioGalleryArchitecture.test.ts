import fs from 'fs';
import path from 'path';
import {createElement} from 'react';
import TestRenderer, {act} from 'react-test-renderer';
import Gallery from '../src/screens/Profile/Gallery';
import {PortfolioGalleryView} from '../src/screens/Profile/gallery/PortfolioGalleryView';

const mockController = {projects: []};
const mockControllerHook = jest.fn((_props: unknown) => mockController);
jest.mock('../src/screens/Profile/gallery/usePortfolioGalleryController', () => ({
  usePortfolioGalleryController: (props: unknown) => mockControllerHook(props),
}));
jest.mock('../src/screens/Profile/gallery/PortfolioGalleryView', () => ({
  PortfolioGalleryView: () => null,
}));

const source = (relativePath: string) =>
  fs.readFileSync(path.resolve(__dirname, '..', relativePath), 'utf8');

describe('portfolio gallery architecture', () => {
  it('passes the profile header to the view and only gallery inputs to its controller', () => {
    const header = createElement('ProfileHeader');
    const props = {identityKey: 'account-one', addFromProjectId: '42'};
    let renderer!: TestRenderer.ReactTestRenderer;
    try {
      act(() => {
        renderer = TestRenderer.create(createElement(Gallery, {...props, header}));
      });
      expect(mockControllerHook).toHaveBeenCalledWith(props);
      expect(renderer.root.findByType(PortfolioGalleryView).props).toEqual({
        controller: mockController,
        header,
      });
    } finally {
      act(() => renderer?.unmount());
    }
  });

  it('keeps network, owner and draft state out of the presentation layer', () => {
    const view = source('src/screens/Profile/gallery/PortfolioGalleryView.tsx');
    const cards = source(
      'src/screens/Profile/gallery/PortfolioProjectGrid.tsx',
    );

    expect(view).not.toContain('services/roknApi');
    expect(view).not.toContain('captureAccountSessionBoundary');
    expect(view).not.toContain('PortfolioEditorDraft');
    expect(view).not.toContain('PortfolioMediaOutbox');
    expect(view).not.toContain('replayPendingPortfolioMediaUploads');
    expect(view).not.toContain('StyleSheet.create');
    expect(view).toContain('<PortfolioProjectGrid');
    expect(view).toContain(
      'onError={() => handleMediaDeliveryError(previewMedia)}',
    );
    expect(view).toContain('handleMediaDeliveryError(media)');
    expect(cards).not.toContain('services/roknApi');
  });

  it('keeps presentation and navigation out of the gallery controller', () => {
    const controller = source(
      'src/screens/Profile/gallery/usePortfolioGalleryController.ts',
    );
    const owner = source(
      'src/screens/Profile/gallery/usePortfolioOwnerBoundary.ts',
    );
    const draft = source(
      'src/screens/Profile/gallery/usePortfolioDraftEditor.ts',
    );
    const replay = source(
      'src/screens/Profile/gallery/usePortfolioMediaReplay.ts',
    );
    const create = source(
      'src/screens/Profile/gallery/usePortfolioCreateFlow.ts',
    );
    const details = source(
      'src/screens/Profile/gallery/usePortfolioProjectDetails.ts',
    );
    const selection = source(
      'src/screens/Profile/gallery/usePortfolioProjectSelection.ts',
    );

    expect(owner).toContain('captureAccountSessionBoundary');
    expect(owner).toContain('previous.scope !== boundary.scope');
    expect(draft).toContain('readPortfolioEditorDraft');
    expect(draft).toContain('writePortfolioEditorDraft');
    expect(draft).toContain('persistenceRevisionRef.current += 1');
    expect(draft).toContain('clearPortfolioEditorDraft(boundary)');
    expect(replay).toContain('replayPendingPortfolioMediaUploads');
    expect(controller).not.toContain('replayPendingPortfolioMediaUploads');
    expect(controller).not.toContain('navigation.navigate');
    expect(controller).not.toContain('StyleSheet.create');
    expect(controller).not.toContain('<View');
    expect(controller).not.toContain('<Modal');
    expect(controller).not.toContain('<Pressable');
    expect(controller.split('\n').length).toBeLessThan(180);
    expect(controller).not.toContain('launchImageLibrary');
    expect(controller).not.toContain('finalizePortfolioItem');
    expect(create).toContain('usePortfolioDraftEditor');
    expect(details).toContain('usePortfolioPublication');
    expect(details).toContain('usePortfolioProjectSelection');
    expect(details).not.toContain('getPortfolioItem');
    expect(selection).toContain('getPortfolioItem');
    expect(selection).toContain('detailGenerationRef');
  });

  it('keeps all gallery styles in the dedicated style module', () => {
    const styles = source('src/screens/Profile/gallery/galleryStyles.ts');
    const view = source('src/screens/Profile/gallery/PortfolioGalleryView.tsx');

    expect(styles).toContain('StyleSheet.create');
    expect(view).toContain(
      "import {galleryStyles as styles} from './galleryStyles'",
    );
  });
});
