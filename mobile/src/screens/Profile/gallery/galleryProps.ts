export type GalleryProps = {
  /** Current session owner (`sessionIdentityKey`); scopes the list query. */
  identityKey: string;
  onSubscriptions?: (hasSubscription: boolean) => void;
  onSharePortfolio?: () => void | Promise<void>;
  onShareablePortfolioChange?: (available: boolean) => void;
  /** Live public portfolio link; each visible project shares its own page. */
  portfolioPublicUrl?: string;
  /** A passed course project to add, from the project screen. */
  addFromProjectId?: string;
  onAddFromProjectHandled?: () => void;
};
