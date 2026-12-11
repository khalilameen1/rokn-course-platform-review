import {useCallback, useEffect, useRef} from 'react';

import {useAppForegroundState} from '../../../hooks/useAppActiveState';
import type {GalleryProps} from './galleryProps';
import type {Project} from './portfolioModel';
import {usePortfolioCreateFlow} from './usePortfolioCreateFlow';
import {usePortfolioLibrary} from './usePortfolioLibrary';
import {usePortfolioMediaReplay} from './usePortfolioMediaReplay';
import {usePortfolioOwnerBoundary} from './usePortfolioOwnerBoundary';
import {usePortfolioProjectDetails} from './usePortfolioProjectDetails';
import {usePortfolioProjectShare} from './usePortfolioProjectShare';

export type {GalleryProps};

/**
 * Gallery orchestration only. Library, create draft/upload, selected-project
 * mutations and post-upload publication each own their own state machine.
 */
export const usePortfolioGalleryController = (props: GalleryProps) => {
  const {onSubscriptions, onSharePortfolio, onShareablePortfolioChange} = props;
  const appActive = useAppForegroundState();
  const mountedRef = useRef(true);
  const createBusyRef = useRef(false);
  const detailMutationBlockedRef = useRef(false);
  const previousAppActiveRef = useRef(appActive);
  const {captureBoundary} = usePortfolioOwnerBoundary();
  const isLoadBlocked = useCallback(
    () => createBusyRef.current || detailMutationBlockedRef.current,
    [],
  );
  const isCreateBusy = useCallback(() => createBusyRef.current, []);
  const isDetailBusy = useCallback(() => detailMutationBlockedRef.current, []);
  const setDetailMutationBlocked = useCallback((blocked: boolean) => {
    detailMutationBlockedRef.current = blocked;
  }, []);
  const library = usePortfolioLibrary({
    identityKey: props.identityKey,
    captureBoundary,
    isLoadBlocked,
    mountedRef,
  });
  const details = usePortfolioProjectDetails({
    onSubscriptions,
    reloadLibraryOrder: library.loadProjects,
    cancelLibraryLoad: library.cancelLoad,
    captureBoundary,
    isCreateBusy,
    libraryProjects: library.projects,
    mountedRef,
    setLibraryProjects: library.setProjects,
    setMutationBlocked: setDetailMutationBlocked,
  });
  const create = usePortfolioCreateFlow({
    onSubscriptions,
    appActive,
    busyRef: createBusyRef,
    cancelLibraryLoad: library.cancelLoad,
    captureBoundary,
    finalizeAfterUpload: details.finalizeAfterUpload,
    isDetailBusy,
    mountedRef,
    onMediaUploaded: details.applyUploadedMedia,
    reconcileProject: details.reconcileProject,
    serverSession: library.serverSession,
    setLibraryProjects: library.setProjects,
    addFromProjectId: props.addFromProjectId,
    onAddFromProjectHandled: props.onAddFromProjectHandled,
  });
  const {hasShareableProjects, loadProjects, projects} = library;
  const openProjectDetails = details.openProject;
  const refreshOpenProject = details.refreshOpenProject;
  const selectedRef = details.selectedRef;
  const shareSelectedProject = usePortfolioProjectShare({
    mountedRef,
    portfolioPublicUrl: props.portfolioPublicUrl,
    selected: details.selected,
  });

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
    };
  }, []);

  useEffect(() => {
    onShareablePortfolioChange?.(hasShareableProjects);
  }, [hasShareableProjects, onShareablePortfolioChange]);

  useEffect(() => {
    const becameActive = appActive && !previousAppActiveRef.current;
    previousAppActiveRef.current = appActive;
    if (!becameActive) return;
    void loadProjects();
    void refreshOpenProject();
  }, [appActive, loadProjects, refreshOpenProject]);

  const replayPortfolioMedia = usePortfolioMediaReplay({
    appActive,
    loadProjects,
    mountedRef,
    refreshOpenProject,
    selectedRef,
    serverSession: library.serverSession,
  });

  const openProject = useCallback(
    (project: Project) => {
      openProjectDetails(project);
      void replayPortfolioMedia().catch(() => undefined);
    },
    [openProjectDetails, replayPortfolioMedia],
  );

  return {
    ...details,
    ...create,

    appActive,
    shareSelectedProject,
    loadError: library.loadError,
    hasMore: library.hasMore,
    loadMore: library.loadMore,
    loadMoreError: library.loadMoreError,
    loading: library.loading,
    loadingMore: library.loadingMore,
    loadProjects,
    handleProjectCoverError: library.handleProjectCoverError,
    handleProjectCoverLoad: library.handleProjectCoverLoad,
    onSharePortfolio,
    openProject,
    projects,
    saving: create.saving || details.saving,
    serverSession: library.serverSession,
  };
};

export type PortfolioGalleryController = ReturnType<
  typeof usePortfolioGalleryController
>;
