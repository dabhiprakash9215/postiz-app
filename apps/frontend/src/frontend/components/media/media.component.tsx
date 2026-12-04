'use client';

import React, {
  ChangeEvent,
  ClipboardEvent,
  FC,
  Fragment,
  useCallback,
  useEffect,
  useMemo,
  useRef,
  useState,
} from 'react';
import { Button } from '@gitroom/react/form/button';
import useSWR from 'swr';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { hasExtension } from '@gitroom/helpers/utils/has.extension';
import { Media } from '@prisma/client';
import { useMediaDirectory } from '@gitroom/react/helpers/use.media.directory';
import { useSettings } from '@gitroom/frontend/components/launches/helpers/use.values';
import EventEmitter from 'events';
import { useToaster } from '@gitroom/react/toaster/toaster';
import clsx from 'clsx';
import { VideoFrame } from '@gitroom/react/helpers/video.frame';
import { useUppyUploader } from '@gitroom/frontend/components/media/new.uploader';
import dynamic from 'next/dynamic';
import { useUser } from '@gitroom/frontend/components/layout/user.context';
import { AiImage } from '@gitroom/frontend/components/launches/ai.image';
import { DropFiles } from '@gitroom/frontend/components/layout/drop.files';
import { deleteDialog } from '@gitroom/react/helpers/delete.dialog';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import { ThirdPartyMedia } from '@gitroom/frontend/components/third-parties/third-party.media';
import { ReactSortable } from 'react-sortablejs';
import { MediaComponentInner } from '@gitroom/frontend/components/launches/helpers/media.settings.component';
import { AiVideo } from '@gitroom/frontend/components/launches/ai.video';
import { useModals } from '@gitroom/frontend/components/layout/new-modal';
import { ThirdPartyMediaLibrary } from '@gitroom/frontend/components/third-parties/third-party.media-library';
import { Dashboard } from '@uppy/react';
import {
  ChevronLeftIcon,
  ChevronRightIcon,
  PlusIcon,
  DeleteCircleIcon,
  CloseCircleIcon,
  DragHandleIcon,
  MediaSettingsIcon,
  InsertMediaIcon,
  DesignMediaIcon,
  VerticalDividerIcon,
  TrashIcon,
} from '@gitroom/frontend/components/ui/icons';
import { useLaunchStore } from '@gitroom/frontend/components/new-launch/store';
import { useShallow } from 'zustand/react/shallow';
import { LoadingComponent } from '@gitroom/frontend/components/layout/loading';
import { useDebounce } from 'use-debounce';
const Polonto = dynamic(
  () => import('@gitroom/frontend/components/launches/polonto'),
  { loading: () => <LoadingComponent width={36} height={36} /> }
);
const showModalEmitter = new EventEmitter();
const designMediaModalOptions = {
  askClose: false,
  closeOnEscape: true,
  fullScreen: true,
  removeLayout: true,
};
export const mediaLibraryDimensions = {
  size: 'min(960px, calc(100vw - 32px))',
  height: 'min(560px, calc(100dvh - 100px))',
};
export const Pagination: FC<{
  current: number;
  totalPages: number;
  setPage: (num: number) => void;
}> = (props) => {
  const t = useT();

  const { current, totalPages, setPage } = props;

  const paginationItems = useMemo(() => {
    // Convert to 1-based for algorithm (current is 0-based)
    const c = current + 1;
    const m = totalPages;

    // If total pages <= 10, show all pages
    if (m <= 10) {
      return Array.from({ length: m }, (_, i) => i + 1);
    }

    const delta = 3;
    const left = c - delta;
    const right = c + delta + 1;
    const range: number[] = [];
    const rangeWithDots: (number | '...')[] = [];
    let l: number | undefined;

    // Build the range of pages to show
    for (let i = 1; i <= m; i++) {
      if (i === 1 || i === m || (i >= left && i < right)) {
        range.push(i);
      }
    }

    // Add dots where there are gaps
    for (const i of range) {
      if (l !== undefined) {
        if (i - l === 2) {
          rangeWithDots.push(l + 1);
        } else if (i - l !== 1) {
          rangeWithDots.push('...');
        }
      }
      rangeWithDots.push(i);
      l = i;
    }

    // Limit to maximum 10 items by trimming pages near edges if needed
    while (rangeWithDots.length > 10) {
      const currentIndex = rangeWithDots.findIndex((item) => item === c);
      if (currentIndex !== -1 && currentIndex > rangeWithDots.length / 2) {
        // Current is in second half, remove one item from start side
        rangeWithDots.splice(2, 1);
      } else {
        // Current is in first half, remove one item from end side
        rangeWithDots.splice(-3, 1);
      }
    }

    return rangeWithDots;
  }, [current, totalPages]);

  return (
    <ul className="flex flex-row flex-wrap items-center gap-1 justify-center mt-[15px]">
      <li className={clsx(current === 0 && 'opacity-20 pointer-events-none')}>
        <div
          className="cursor-pointer inline-flex items-center justify-center whitespace-nowrap rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 h-10 px-4 py-2 gap-1 ps-2.5 text-gray-400 hover:text-white border-[#1F1F1F] hover:bg-forth"
          aria-label="Go to previous page"
          onClick={() => setPage(current - 1)}
        >
          <ChevronLeftIcon className="lucide lucide-chevron-left h-4 w-4" />
          <span className="mobile:hidden">{t('previous', 'Previous')}</span>
        </div>
      </li>
      {paginationItems.map((item, index) => (
        // phones show "2 / 6" instead of the page numbers
        <li key={index} className="mobile:hidden">
          {item === '...' ? (
            <span className="inline-flex items-center justify-center h-10 w-10 text-textColor select-none">
              ...
            </span>
          ) : (
            <div
              aria-current="page"
              onClick={() => setPage(item - 1)}
              className={clsx(
                'cursor-pointer inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 border hover:bg-forth h-10 w-10 hover:text-white border-newBorder',
                current === item - 1
                  ? 'bg-forth !text-white'
                  : 'text-textColor hover:text-white'
              )}
            >
              {item}
            </div>
          )}
        </li>
      ))}
      <li className="hidden mobile:flex h-10 items-center px-[8px] text-[14px] text-textColor">
        {current + 1} / {totalPages}
      </li>
      <li
        className={clsx(
          current + 1 === totalPages && 'opacity-20 pointer-events-none'
        )}
      >
        <a
          className="text-textColor hover:text-white group cursor-pointer inline-flex items-center justify-center whitespace-nowrap rounded-md text-sm font-medium ring-offset-background transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 disabled:pointer-events-none disabled:opacity-50 [&_svg]:pointer-events-none [&_svg]:size-4 [&_svg]:shrink-0 h-10 px-4 py-2 gap-1 pe-2.5 text-gray-400 border-[#1F1F1F] hover:bg-forth"
          aria-label="Go to next page"
          onClick={() => setPage(current + 1)}
        >
          <span className="mobile:hidden">{t('next', 'Next')}</span>
          <ChevronRightIcon className="lucide lucide-chevron-right h-4 w-4" />
        </a>
      </li>
    </ul>
  );
};
export const ShowMediaBoxModal: FC = () => {
  const modals = useModals();
  const t = useT();
  useEffect(() => {
    showModalEmitter.on('show-modal', (cCallback) => {
      modals.openModal({
        title: t('media_library', 'Media Library'),
        askClose: false,
        closeOnEscape: true,
        ...mediaLibraryDimensions,
        children: (close) => (
          <MediaBox
            setMedia={(media) => cCallback(media[0])}
            closeModal={close}
          />
        ),
      });
    });
    return () => {
      showModalEmitter.removeAllListeners('show-modal');
    };
  }, []);
  return null;
};
export const showMediaBox = (
  callback: (params: { id: string; path: string }) => void
) => {
  showModalEmitter.emit('show-modal', callback);
};
const CHUNK_SIZE = 1024 * 1024;
const MAX_UPLOAD_SIZE = 1024 * 1024 * 1024; // 1 GB
export const MediaBox: FC<{
  setMedia: (params: { id: string; path: string }[]) => void;
  standalone?: boolean;
  type?: 'image' | 'image-static' | 'video';
  closeModal: () => void;
}> = ({ type, standalone, setMedia, closeModal }) => {
  const [page, setPage] = useState(0);
  const [search, setSearch] = useState('');
  const [debouncedSearch] = useDebounce(search, 300);
  const fetch = useFetch();
  const modals = useModals();
  const toaster = useToaster();
  useEffect(() => {
    setPage(0);
  }, [debouncedSearch]);
  const loadMedia = useCallback(async () => {
    const params = new URLSearchParams({ page: String(page) });
    if (debouncedSearch.trim()) {
      params.set('search', debouncedSearch.trim());
    }
    return (await fetch(`/media?${params.toString()}`)).json();
  }, [page, debouncedSearch]);
  const { data, mutate, isLoading } = useSWR(
    `get-media-${page}-${debouncedSearch}`,
    loadMedia
  );
  const [selected, setSelected] = useState([]);
  const t = useT();
  const uploaderRef = useRef<HTMLInputElement>(null);
  const mediaDirectory = useMediaDirectory();
  const [loading, setLoading] = useState(false);

  const [connecting, setConnecting] = useState(false);
  const [driveAccountId, setDriveAccountId] = useState('');
  const { data: driveData, error: driveError, isLoading: driveLoading } = useSWR(
    'drive-media-accounts',
    async () => {
      const response = await fetch('/media/drive/accounts');
      if (!response.ok) throw new Error('Could not check your Google Drive connection.');
      return (await response.json()) as { accounts: Array<{ id: string; email: string }> };
    }
  );
  const driveAccounts = driveData?.accounts ?? [];
  const driveAccount = driveAccounts.find(({ id }) => id === driveAccountId) ?? driveAccounts[0];
  const openGoogleConnection = async () => {
    setConnecting(true);
    try {
      const response = await fetch('/google-workspace/connect?drive=1');
      const data = await response.json();
      if (!response.ok || !data.url) throw new Error(data.message || 'Could not connect to Google Drive.');
      sessionStorage.setItem('google-workspace-return', '/media');
      window.location.assign(data.url);
    } catch (error) {
      toaster.show(error instanceof Error ? error.message : 'Could not connect to Google Drive.', 'warning');
      setConnecting(false);
    }
  };

  const allowedFileTypes = {
    image: 'image/*',
    'image-static': 'image/jpeg,image/png',
    video: 'video/mp4',
  };
  const acceptedFiles = type ? allowedFileTypes[type] : 'image/*,video/mp4';

  const uppy = useUppyUploader({
    allowedFileTypes: acceptedFiles,
    accountId: driveAccount?.id,
    onUploadSuccess: async (arr) => {
      await mutate();
      if (standalone) {
        return;
      }
      setSelected((prevSelected) => {
        return [...prevSelected, ...arr];
      });
    },
    onStart: () => setLoading(true),
    onEnd: () => setLoading(false),
  });

  // uploader messages (errors, processing warnings) stay after the upload ends
  const [uploadInfo, setUploadInfo] = useState(false);
  useEffect(() => {
    const show = () => setUploadInfo(true);
    const hide = () => setUploadInfo(false);
    uppy.on('info-visible', show);
    uppy.on('info-hidden', hide);
    return () => {
      uppy.off('info-visible', show);
      uppy.off('info-hidden', hide);
    };
  }, [uppy]);

  const addRemoveSelected = useCallback(
    (media: any) => () => {
      if (standalone) {
        return;
      }
      const exists = selected.find((p: any) => p.id === media.id);
      if (exists) {
        setSelected(selected.filter((f: any) => f.id !== media.id));
        return;
      }
      setSelected([...selected, media]);
    },
    [selected]
  );

  const addMedia = useCallback(async () => {
    if (standalone) {
      return;
    }
    // @ts-ignore
    setMedia(selected);
    closeModal();
  }, [selected, setMedia, standalone, closeModal]);

  const addToUpload = useCallback(
    async (e: ChangeEvent<HTMLInputElement>) => {
      if (!driveAccount) return;
      const files = Array.from(e.target.files || []);
      e.target.value = '';
      const totalSize = files.reduce((acc, file) => acc + file.size, 0);

      if (totalSize > MAX_UPLOAD_SIZE) {
        toaster.show(
          t(
            'upload_size_limit_exceeded',
            'Upload size limit exceeded. Maximum 1 GB per upload session.'
          ),
          'warning'
        );
        return;
      }

      // @ts-ignore
      uppy.addFiles(files);
    },
    [toaster, t, driveAccount, uppy]
  );

  const dragAndDrop = useCallback(
    async (files: File[]) => {
      if (!driveAccount) return;

      const totalSize = files.reduce((acc, file) => acc + file.size, 0);

      if (totalSize > MAX_UPLOAD_SIZE) {
        toaster.show(
          t(
            'upload_size_limit_exceeded',
            'Upload size limit exceeded. Maximum 1 GB per upload session.'
          ),
          'warning'
        );
        return;
      }

      // @ts-ignore
      uppy.addFiles(files);
    },
    [toaster, t, driveAccount, uppy]
  );

  const maximize = useCallback(
    (media: Media) => async (e: any) => {
      e.stopPropagation();
      modals.openModal({
        title: '',
        top: 10,
        children: (
          <div className="w-full h-full p-[50px]">
            {hasExtension(media.path, 'mp4') ? (
              <VideoFrame
                autoplay={true}
                url={mediaDirectory.set(media.path)}
              />
            ) : (
              <img
                width="100%"
                height="100%"
                className="w-full h-full max-h-[100%] max-w-[100%] object-cover"
                src={mediaDirectory.set(media.path)}
                alt="media"
              />
            )}
          </div>
        ),
      });
    },
    []
  );

  const deleteImage = useCallback(
    (media: Media) => async (e: any) => {
      e.stopPropagation();
      if (
        !(await deleteDialog(
          t(
            'are_you_sure_you_want_to_delete_the_image',
            'Are you sure you want to delete the image?'
          )
        ))
      ) {
        return;
      }
      await fetch(`/media/${media.id}`, {
        method: 'DELETE',
      });
      mutate();
    },
    [mutate]
  );

  // phones have no hover, so the selected media are deleted together
  const deleteSelected = useCallback(async () => {
    if (
      !(await deleteDialog(
        t(
          'are_you_sure_you_want_to_delete_selected_media',
          'Are you sure you want to delete the selected media?'
        )
      ))
    ) {
      return;
    }
    const toDelete = selected;
    setSelected([]);
    try {
      await Promise.all(
        toDelete.map((media: any) =>
          fetch(`/media/${media.id}`, {
            method: 'DELETE',
          })
        )
      );
    } finally {
      const result = await mutate();
      // deleting a whole last page leaves nothing to show there
      if (page >= (result?.pages || 1)) {
        setPage(Math.max(0, (result?.pages || 1) - 1));
      }
    }
  }, [selected, mutate, page, t]);

  const btn = useMemo(() => {
    if (!driveAccount) return null;
    return (
      <button
        type="button"
        disabled={loading}
        aria-busy={loading}
        onClick={() => uploaderRef.current?.click()}
        className="relative flex h-[42px] cursor-pointer items-center justify-center gap-2 rounded-[10px] bg-[#C73E13] px-[16px] text-[14px] font-semibold text-white transition-colors hover:bg-[#A83210] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#C73E13] disabled:cursor-wait"
      >
        {loading ? (
          <div className="absolute left-[50%] top-[50%] -translate-y-[50%] -translate-x-[50%]">
            <div className="animate-spin h-[20px] w-[20px] border-4 border-white border-t-transparent rounded-full" />
          </div>
        ) : (
          <PlusIcon size={14} />
        )}
        <span className={loading ? 'opacity-0' : undefined}>{t('upload_files', 'Upload files')}</span>
      </button>
    );
  }, [t, loading, driveAccount]);

  const visibleMedia: Media[] = (data?.results || []).filter((media: Media) => {
    if (type === 'video') return hasExtension(media.path, 'mp4');
    if (type === 'image') return !hasExtension(media.path, 'mp4');
    if (type === 'image-static') {
      return ['jpg', 'jpeg', 'png'].some((extension) => hasExtension(media.path, extension));
    }
    return true;
  });
  const isEmpty = !isLoading && visibleMedia.length === 0;
  const showToolbar = isLoading || !!data?.results?.length || !!search;

  return (
    <DropFiles disabled={loading || !driveAccount} className="flex min-h-0 flex-1 flex-col" onDrop={dragAndDrop}>
      <div className="flex min-h-0 flex-1 flex-col gap-[14px]">
        <input type="file" ref={uploaderRef} onChange={addToUpload} accept={acceptedFiles} className="hidden" multiple />
        <div className="flex shrink-0 flex-wrap items-center justify-between gap-3 rounded-[12px] border border-newBorder bg-newBgColorInner px-4 py-3">
          <div className="min-w-0">
            <div className="text-sm font-semibold">Google Drive</div>
            <div className="text-xs text-textItemBlur">
              {driveLoading ? 'Checking connection?' : driveError ? 'Could not check your connection.' : driveAccount ? 'New uploads go directly to your Drive.' : 'Connect your account to upload photos and videos.'}
            </div>
          </div>
          <div className="flex max-w-full flex-wrap items-center gap-2">
            {driveAccount && (
              <select
                aria-label="Google Drive upload account"
                value={driveAccount.id}
                disabled={loading}
                onChange={(event) => setDriveAccountId(event.target.value)}
                className="max-w-full rounded-lg border border-newBorder bg-newBgColorInner px-3 py-2 text-sm"
              >
                {driveAccounts.map((account) => <option key={account.id} value={account.id}>{account.email}</option>)}
              </select>
            )}
            {!driveLoading && (
              <Button secondary={!!driveAccount} disabled={connecting || loading} onClick={openGoogleConnection}>
                {connecting ? 'Connecting?' : driveAccount ? 'Add or reconnect account' : 'Connect Google Drive'}
              </Button>
            )}
          </div>
        </div>
        <div
          className={clsx(
            'flex shrink-0 items-center gap-[12px] mobile:flex-wrap',
            !showToolbar && 'hidden'
          )}
        >
          <div className="flex-1 mobile:basis-full">
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              aria-label={t('search_media_by_name', 'Search by file name')}
              placeholder={t('search_media_by_name', 'Search by file name')}
              className="w-full h-[44px] px-[14px] rounded-[10px] bg-newBgColorInner border border-newTableBorder text-[14px] outline-none focus:border-[#FF5B1F] focus:ring-2 focus:ring-[#FF5B1F]/15 transition-all"
            />
          </div>
          <div className={clsx('flex gap-[8px]', isEmpty && 'hidden', !standalone && 'mobile:hidden')}>
            {btn}
            <ThirdPartyMediaLibrary onImported={() => mutate()} />
          </div>
          {!!selected.length && (
            <div
              onClick={deleteSelected}
              className="hidden mobile:flex basis-full justify-center items-center gap-[8px] h-[24px] text-[15px] font-[600] text-[#FF3F3F] cursor-pointer select-none"
            >
              <TrashIcon size={18} />
              {t('delete_selected', 'Delete Selected')} ({selected.length})
            </div>
          )}
        </div>
        <div
          className={clsx(
            'relative w-full shrink-0 pointer-events-none',
            !loading && !uploadInfo && 'hidden'
          )}
        >
          <div className="w-full h-[46px] overflow-hidden absolute left-0 bg-newBgColorInner uppyChange">
            <Dashboard
              height={46}
              uppy={uppy}
              id={`uploader`}
              showProgressDetails={true}
              hideUploadButton={true}
              hideRetryButton={true}
              hidePauseResumeButton={true}
              hideCancelButton={true}
              hideProgressAfterFinish={true}
            />
          </div>
          <div className="w-full h-[46px] uppyChange" />
        </div>
        <div
          className={clsx(
            'relative flex min-h-[180px] flex-1 flex-col overflow-y-auto rounded-[16px] scrollbar scrollbar-thumb-newColColor scrollbar-track-newBgColorInner',
            isEmpty && 'border border-dashed border-[#E45B2F]/50 bg-[#FF5B1F]/[0.035]'
          )}
        >
          <div
            className={clsx(
              isEmpty
                ? 'm-auto flex w-full max-w-[420px] flex-col items-center px-5 py-6 text-center'
                : 'absolute inset-0 grid auto-rows-max grid-cols-[repeat(auto-fill,minmax(134px,1fr))] gap-3 overflow-y-auto p-[3px] mobile:grid-cols-2'
            )}
          >
            {isEmpty && (
              <>
                <div aria-hidden="true" className="mb-4 flex h-[58px] w-[58px] items-center justify-center rounded-[18px] border border-[#FF5B1F]/20 bg-[#FF5B1F]/10 text-[#E55426]">
                  <InsertMediaIcon size={28} />
                </div>
                <p className="text-[21px] font-semibold tracking-[-0.025em] text-textColor mobile:text-[18px]">
                  {debouncedSearch
                    ? t(
                        'no_media_match_search',
                        'No media matches your search'
                      )
                    : t('no_media_available', 'No media available')}
                </p>
                <p className="mt-1 text-[14px] leading-5 text-textItemBlur">
                  {driveAccount && t('drop_media_or_upload', 'Drag and drop files here, or upload from your device.')}
                </p>
                <div className="mt-5 flex flex-wrap justify-center gap-2">
                  {btn}
                  <ThirdPartyMediaLibrary onImported={() => mutate()} />
                </div>
                <p className="mt-3 text-[12px] text-textItemBlur">
                  {driveAccount && 'Images up to 30 MB. MP4 videos up to 1 GB.'}
                </p>
              </>
            )}
            {isLoading && (
              <>
                {[...new Array(16)].map((_, i) => (
                  <div
                    className={clsx(
                      'aspect-square rounded-[10px]'
                    )}
                    key={i}
                  >
                    <div className="w-full h-full bg-newSep rounded-[6px] animate-pulse" />
                  </div>
                ))}
              </>
            )}
            {visibleMedia.map((media) => (
                <div
                  className={clsx(
                    'group min-w-0 rounded-[10px] aspect-square',
                    !standalone && 'cursor-pointer'
                  )}
                  key={media.id}
                >
                  <div
                    className={clsx(
                      'w-full h-full rounded-[12px] border-[3px] relative transition-all',
                      !!selected.find((p) => p.id === media.id)
                        ? 'border-[#FF5B1F] shadow-[0_6px_16px_-4px_rgba(255,91,31,0.3)]'
                        : 'border-transparent hover:border-[#FF5B1F]/30'
                    )}
                    onClick={addRemoveSelected(media)}
                  >
                    {!!selected.find((p: any) => p.id === media.id) ? (
                      <div className="text-white flex z-[101] justify-center items-center text-[13px] font-[700] w-[24px] h-[24px] rounded-full bg-[#FF5B1F] shadow-sm absolute -bottom-[10px] -end-[10px]">
                        {selected.findIndex((z: any) => z.id === media.id) + 1}
                      </div>
                    ) : (
                      <DeleteCircleIcon
                        className={clsx(
                          'cursor-pointer hidden z-[100] group-hover:block absolute -top-[5px] -end-[5px]',
                          // the picker deletes the selected media on phones
                          !standalone && 'mobile:!hidden'
                        )}
                        onClick={deleteImage(media)}
                      />
                    )}
                    <div
                      className={clsx(
                        'absolute bottom-[10px] start-[10px] end-[10px] z-[100] truncate text-end mobile:text-[12px] rounded-[4px] px-[6px] bg-black/60 text-white',
                        !standalone && 'mobile:hidden'
                      )}
                    >
                      {media.originalName}
                    </div>
                    <div className="w-full h-full rounded-[6px] overflow-hidden relative">
                      <div className="absolute z-[20] left-[50%] top-[50%] -translate-x-[50%] -translate-y-[50%]">
                        <div
                          onClick={maximize(media)}
                          className={clsx(
                            'cursor-pointer p-[4px] bg-black/40 hidden group-hover:block hover:scale-150 transition-all',
                            !standalone && 'mobile:!hidden'
                          )}
                        >
                          <svg
                            width="30"
                            height="30"
                            viewBox="0 0 14 14"
                            fill="none"
                            xmlns="http://www.w3.org/2000/svg"
                          >
                            <path
                              d="M2 9H0V14H5V12H2V9ZM0 5H2V2H5V0H0V5ZM12 12H9V14H14V9H12V12ZM9 0V2H12V5H14V0H9Z"
                              fill="#F1F5F9"
                            />
                          </svg>
                        </div>
                      </div>
                      {hasExtension(media.path, 'mp4') ? (
                        <VideoFrame url={mediaDirectory.set(media.path)} />
                      ) : (
                        <img
                          width="100%"
                          height="100%"
                          className="w-full h-full object-cover"
                          src={mediaDirectory.set(media.path)}
                          alt="media"
                        />
                      )}
                    </div>
                  </div>
                </div>
              ))}
          </div>
        </div>
        {(data?.pages || 0) > 1 && (
          <Pagination
            current={page}
            totalPages={data?.pages}
            setPage={setPage}
          />
        )}
        {!standalone && (
          <div className={clsx(
            'flex shrink-0 justify-end gap-2 border-t border-newBorder pt-[14px] mobile:flex-col',
            isEmpty && selected.length === 0 && 'mobile:hidden'
          )}>
            {!isLoading && !isEmpty && (
              <div className="hidden mobile:flex gap-[8px] mobile:child:flex-1">
                {btn}
                <ThirdPartyMediaLibrary onImported={() => mutate()} />
              </div>
            )}
            <button
              type="button"
              onClick={closeModal}
              className="flex h-[42px] cursor-pointer items-center justify-center rounded-[10px] border border-newBorder px-[16px] text-[14px] font-medium text-textColor transition-colors hover:bg-boxHover mobile:hidden"
            >
              {t('cancel', 'Cancel')}
            </button>
            {!isLoading && (!isEmpty || selected.length > 0) && (
              <button
                type="button"
                onClick={addMedia}
                disabled={selected.length === 0}
                className="flex h-[42px] cursor-pointer items-center justify-center rounded-[10px] bg-[#C73E13] px-[16px] text-[14px] font-semibold text-white transition-colors hover:bg-[#A83210] disabled:cursor-not-allowed disabled:bg-boxFocused disabled:text-textItemBlur"
              >
                {t('add_selected_media', 'Add selected media')}
                {selected.length > 0 && ` (${selected.length})`}
              </button>
            )}
          </div>
        )}
      </div>
    </DropFiles>
  );
};
export const MultiMediaComponent: FC<{
  label: string;
  description: string;
  mediaType?: 'video';
  mediaNotAvailable?: boolean;
  dummy: boolean;
  allData: {
    content: string;
    id?: string;
    image?: Array<{
      id: string;
      path: string;
    }>;
  }[];
  value?: Array<{
    path: string;
    id: string;
  }>;
  text: string;
  name: string;
  error?: any;
  onOpen?: () => void;
  onClose?: () => void;
  toolBar?: React.ReactNode;
  // after the tools, outside of their scroll
  toolBarEnd?: React.ReactNode;
  toolsClassName?: string;
  toolsStyle?: React.CSSProperties;
  information?: React.ReactNode;
  insertInContent?: (media: Array<{ id: string; path: string }>) => void;
  onChange: (event: {
    target: {
      name: string;
      value?: Array<{
        id: string;
        path: string;
        alt?: string;
        thumbnail?: string;
        thumbnailTimestamp?: number;
      }>;
    };
  }) => void;
}> = (props) => {
  const {
    name,
    error,
    text,
    onChange,
    value,
    allData,
    dummy,
    toolBar,
    toolBarEnd,
    toolsClassName,
    toolsStyle,
    information,
    mediaNotAvailable,
    insertInContent,
  } = props;
  const user = useUser();
  const modals = useModals();
  const t = useT();
  useEffect(() => {
    if (value) {
      setCurrentMedia(value);
    }
  }, [value]);

  const [currentMedia, setCurrentMedia] = useState(value);
  const mediaDirectory = useMediaDirectory();
  const changeMedia = useCallback(
    (
      m:
        | {
            path: string;
            id: string;
          }
        | {
            path: string;
            id: string;
          }[]
    ) => {
      const mediaArray = Array.isArray(m) ? m : [m];
      if (insertInContent) {
        insertInContent(mediaArray);
        return;
      }

      const newMedia = [...(currentMedia || []), ...mediaArray];
      setCurrentMedia(newMedia);
      onChange({
        target: {
          name,
          value: newMedia,
        },
      });
    },
    [currentMedia, insertInContent]
  );
  const showModal = useCallback(() => {
    modals.openModal({
      title: t('media_library', 'Media Library'),
      askClose: false,
      closeOnEscape: true,
      ...mediaLibraryDimensions,
      children: (close) => (
        <MediaBox
          setMedia={changeMedia}
          closeModal={close}
          type={insertInContent ? 'image' : props.mediaType}
        />
      ),
    });
  }, [changeMedia, insertInContent, props.mediaType, t]);

  const clearMedia = useCallback(
    (topIndex: number) => () => {
      const newMedia = currentMedia?.filter((f, index) => index !== topIndex);
      setCurrentMedia(newMedia);
      onChange({
        target: {
          name,
          value: newMedia,
        },
      });
    },
    [currentMedia]
  );

  const designMedia = useCallback(() => {
    if (!!user?.tier?.ai && !dummy) {
      modals.openModal({
        ...designMediaModalOptions,
        children: (close) => (
          <Polonto setMedia={changeMedia} closeModal={close} />
        ),
      });
    }
  }, [changeMedia, dummy, modals, user?.tier?.ai]);

  return (
    <>
      <div className="b1 flex flex-col gap-[8px] mobile:gap-[16px] rounded-bl-[8px] select-none w-full">
        <div className="flex gap-[10px] px-[12px] mobile:px-0 mobile:empty:hidden">
          {!!currentMedia?.length && (
            <ReactSortable
              list={currentMedia}
              setList={(value) =>
                onChange({ target: { name: 'upload', value } })
              }
              className="flex gap-[10px] sortable-container"
              animation={200}
              swap={true}
              handle=".dragging"
            >
              {currentMedia.map((media, index) => (
                  <div key={media.id} className="cursor-pointer rounded-[5px] w-[40px] h-[40px] mobile:w-[60px] mobile:h-[60px] mobile:rounded-[8px] border-2 mobile:border-0 border-tableBorder relative flex transition-all">
                    <DragHandleIcon className="z-[20] dragging absolute pe-[1px] pb-[3px] -start-[4px] -top-[4px] cursor-move" />

                    <div className="w-full h-full relative group">
                      <div
                        onClick={async () => {
                          modals.openModal({
                            title: t('media_settings', 'Media Settings'),
                            size: '720px',
                            children: (close) => (
                              <MediaComponentInner
                                media={media as any}
                                onClose={close}
                                onSelect={(value: any) => {
                                  onChange({
                                    target: {
                                      name: 'upload',
                                      value: currentMedia.map((p) => {
                                        if (p.id === media.id) {
                                          return {
                                            ...p,
                                            ...value,
                                          };
                                        }
                                        return p;
                                      }),
                                    },
                                  });
                                }}
                              />
                            ),
                          });
                        }}
                        className="absolute top-[50%] left-[50%] -translate-x-[50%] -translate-y-[50%] bg-black/80 rounded-[10px] opacity-0 group-hover:opacity-100 transition-opacity z-[9]"
                      >
                        <MediaSettingsIcon className="cursor-pointer relative z-[200]" />
                      </div>
                      {hasExtension(media?.path, 'mp4') ? (
                        <VideoFrame url={mediaDirectory.set(media?.path)} />
                      ) : (
                        <img
                          className="w-full h-full object-cover rounded-[4px] mobile:rounded-[8px]"
                          src={mediaDirectory.set(media?.path)}
                        />
                      )}
                    </div>

                    <CloseCircleIcon
                      onClick={clearMedia(index)}
                      className="absolute -end-[4px] -top-[4px] mobile:-end-[8px] mobile:-top-[8px] mobile:w-[24px] mobile:h-[24px] z-[20] rounded-full bg-white"
                    />
                  </div>
              ))}
            </ReactSortable>
          )}
        </div>
        {/* on phones the info stays with the post, the tools can move to the bottom */}
        {information && (
          <div className="hidden mobile:flex justify-end">{information}</div>
        )}
        <div
          className={clsx(
            'flex gap-[8px] px-[12px] mobile:px-0 border-t border-newColColor mobile:border-t-0 w-full b1 text-textColor',
            toolsClassName
          )}
          style={toolsStyle}
        >
          <div className="flex gap-[8px] mobile:gap-[4px] mobile:flex-1 mobile:min-w-0 mobile:overflow-x-auto mobile:scrollbar-none b1">
            {!mediaNotAvailable && (
              <div className="flex py-[10px] mobile:py-0 mobile:shrink-0 b2 items-center gap-[4px]">
                <div
                  onClick={showModal}
                  className="cursor-pointer h-[30px] mobile:h-[40px] mobile:min-w-[40px] rounded-[6px] mobile:rounded-[8px] justify-center items-center flex bg-newColColor mobile:bg-newSettings px-[8px]"
                >
                  <div className="flex gap-[8px] items-center">
                    <div>
                      <InsertMediaIcon className="mobile:w-[20px] mobile:h-[20px]" />
                    </div>
                    <div className="text-[10px] font-[600] maxMedia:hidden block">
                      {t('insert_media', 'Insert Media')}
                    </div>
                  </div>
                </div>
                <div
                  onClick={designMedia}
                  className="cursor-pointer h-[30px] rounded-[6px] justify-center items-center flex bg-newColColor px-[8px] mobile:hidden"
                >
                  <div className="flex gap-[5px] items-center">
                    <div>
                      <DesignMediaIcon />
                    </div>
                    <div className="text-[10px] font-[600] iconBreak:hidden block">
                      {t('design_media', 'Design Media')}
                    </div>
                  </div>
                </div>

                {!insertInContent && (
                  <ThirdPartyMedia allData={allData} onChange={changeMedia} />
                )}

                {!!user?.tier?.ai && (
                  <>
                    <AiImage value={text} onChange={changeMedia} />
                    {!insertInContent && (
                      <AiVideo value={text} onChange={changeMedia} />
                    )}
                  </>
                )}
              </div>
            )}
            {!mediaNotAvailable && (
              <div
                className={clsx(
                  'text-newColColor h-full flex items-center mobile:shrink-0 mobile:px-[4px]',
                  !toolBar && 'mobile:hidden'
                )}
              >
                <VerticalDividerIcon />
              </div>
            )}
            {!!toolBar && (
              <div className="flex py-[10px] mobile:py-0 mobile:shrink-0 b2 items-center gap-[4px]">
                {toolBar}
              </div>
            )}
            {!!toolBar && (
              <div className="hidden mobile:block sticky end-0 shrink-0 w-[40px] pointer-events-none bg-gradient-to-l rtl:bg-gradient-to-r from-newBgColorInner" />
            )}
          </div>
          {toolBarEnd}
          {information && (
            <div className="flex-1 justify-end flex py-[10px] mobile:hidden b2 items-center gap-[4px]">
              {information}
            </div>
          )}
        </div>
      </div>
      <div className="text-[12px] text-red-400">{error}</div>
    </>
  );
};
export const MediaComponent: FC<{
  label: string;
  description: string;
  value?: {
    path: string;
    id: string;
  };
  name: string;
  onChange: (event: {
    target: {
      name: string;
      value?: {
        id: string;
        path: string;
      };
    };
  }) => void;
  type?: 'image' | 'video';
  width?: number;
  height?: number;
}> = (props) => {
  const t = useT();

  const { name, type, label, description, onChange, value, width, height } =
    props;
  const { getValues } = useSettings();
  const user = useUser();
  useEffect(() => {
    const settings = getValues()[props.name];
    if (settings) {
      setCurrentMedia(settings);
    }
  }, []);
  const [currentMedia, setCurrentMedia] = useState(value);
  const modals = useModals();
  const mediaDirectory = useMediaDirectory();

  const changeMedia = useCallback((m: { path: string; id: string }[]) => {
    setCurrentMedia(m[0]);
    onChange({
      target: {
        name,
        value: m[0],
      },
    });
  }, [name, onChange]);
  const showDesignModal = useCallback(() => {
    modals.openModal({
      ...designMediaModalOptions,
      children: (close) => (
        <Polonto
          width={width}
          height={height}
          setMedia={changeMedia}
          closeModal={close}
        />
      ),
    });
  }, [changeMedia, height, modals, width]);
  const showModal = useCallback(() => {
    modals.openModal({
      title: t('media_library', 'Media Library'),
      askClose: false,
      closeOnEscape: true,
      ...mediaLibraryDimensions,
      children: (close) => (
        <MediaBox setMedia={changeMedia} closeModal={close} type={type} />
      ),
    });
  }, [t]);
  const clearMedia = useCallback(() => {
    setCurrentMedia(undefined);
    onChange({
      target: {
        name,
        value: undefined,
      },
    });
  }, [value]);
  return (
    <div className="flex flex-col gap-[8px]">
      <div className="text-[14px]">{label}</div>
      <div className="text-[12px]">{description}</div>
      {!!currentMedia && (
        <div className="my-[20px] cursor-pointer w-[200px] h-[200px] border-2 border-tableBorder">
          <img
            className="w-full h-full object-cover"
            src={currentMedia.path}
            onClick={() => window.open(mediaDirectory.set(currentMedia.path))}
          />
        </div>
      )}
      <div className="flex gap-[5px]">
        <Button onClick={showModal}>{t('select', 'Select')}</Button>
        <Button
          onClick={showDesignModal}
          className="!bg-customColor45 mobile:hidden"
        >
          {t('editor', 'Editor')}
        </Button>
        <Button secondary={true} onClick={clearMedia}>
          {t('clear', 'Clear')}
        </Button>
      </div>
    </div>
  );
};
