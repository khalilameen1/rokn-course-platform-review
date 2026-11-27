import fs from 'fs';
import path from 'path';

const source = (relativePath: string) =>
  fs.readFileSync(path.resolve(__dirname, '..', relativePath), 'utf8');

describe('post-learning journey contract', () => {
  it('keeps a passed project separate from an explicitly authored portfolio item', () => {
    const project = source('src/components/VideoPlayer/ProjectTransition.tsx');
    const createFlow = source(
      'src/screens/Profile/gallery/usePortfolioCreateFlow.ts',
    );

    // The passed project only opens the add sheet preselected; the learner
    // still authors and confirms the portfolio item.
    expect(project).toMatch(
      /openRootTab\(navigation, 'Profile', \{\s*tab: 'portfolio',\s*addPortfolioProjectId: project\.id,\s*\}\)/,
    );
    expect(project).not.toContain('createPortfolioItem');
    expect(createFlow).toContain('setDraftMediaAssets([])');
    expect(createFlow).toContain('!draftMediaAssets.length');
    expect(createFlow).not.toContain('writeLocalPortfolioDrafts');
    expect(createFlow).not.toContain("source: 'local'");
  });

  it('renders the immutable certificate wording and verification URL from the API', () => {
    const certificates = source('src/screens/Profile/Certificates.tsx');
    const officialPreview = source(
      'src/screens/Profile/certificates/CertificateArtifactPreview.tsx',
    );
    const api = source('src/services/api/certificates.ts');

    expect(api).toContain('certificate_text_template_key');
    expect(api).toContain('certificate_text');
    expect(api).toContain('CERTIFICATE_TEXT_CONTRACT_INVALID');
    expect(api).toContain('course_id');
    expect(api).not.toContain('certificate_id');
    expect(api).not.toContain('download_url');
    expect(api).not.toContain('portfolio_url');
    expect(api).not.toContain('share_url');
    expect(certificates).toContain(
      'certificateUrl={certificate.certificateUrl}',
    );
    expect(certificates).toContain(
      "pending={certificate.status === 'pending'}",
    );
    expect(certificates).not.toContain('certificateUrlFor');
    expect(certificates).not.toContain('أتم بنجاح كورس');
    expect(certificates).not.toContain('const CertificateArtwork');
    expect(officialPreview).not.toContain('<CertificateArtwork');
    expect(officialPreview).toContain('source={{uri: certificateUrl}}');
    expect(officialPreview).toContain('setArtifactLoaded(true)');
  });
});
