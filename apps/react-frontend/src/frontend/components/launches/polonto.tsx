'use client';

import { FC, useEffect, useId, useMemo, useState } from 'react';
import { observer } from 'mobx-react-lite';
import 'polotno/polotno.blueprint.css';
import './polonto/editor.css';
import { createStore, type StoreType } from 'polotno/model/store';
import Workspace from 'polotno/canvas/workspace';
import { PolotnoContainer, SidePanelWrap, WorkspaceWrap } from 'polotno';
import { SidePanel, DEFAULT_SECTIONS } from 'polotno/side-panel';
import Toolbar from 'polotno/toolbar/toolbar';
import { ZoomGroup } from 'polotno/toolbar/zoom-buttons';
import { uploadToGoogleDrive } from '@gitroom/react/helpers/drive.upload';
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { PictureGeneratorSection } from '@gitroom/frontend/components/launches/polonto/polonto.picture.generation';
import { useUser } from '@gitroom/frontend/components/layout/user.context';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import { useLaunchStore } from '@gitroom/frontend/components/new-launch/store';
import { CloseIcon, DesignMediaIcon } from '@gitroom/frontend/components/ui/icons';

const CanvasDimensions = observer(({ store }: { store: StoreType }) => {
  const page = store.activePage;
  return page ? <span>{page.computedWidth} × {page.computedHeight} px</span> : null;
});

const Polonto: FC<{
  setMedia: (params: { id: string; path: string }[]) => void;
  closeModal: () => void;
  width?: number;
  height?: number;
}> = ({ setMedia, closeModal, width = 540, height = 675 }) => {
  const t = useT();
  const titleId = useId();
  const fetch = useFetch();
  const { plontoKey } = useVariables();
  const [store] = useState(() => {
    const editor = createStore({ key: plontoKey, showCredit: false });
    editor.addPage({ width, height });
    editor.history.clear();
    return editor;
  });
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState('');

  const setActivateExitButton = useLaunchStore((state) => state.setActivateExitButton);
  useEffect(() => {
    setActivateExitButton(false);
    return () => setActivateExitButton(true);
  }, [setActivateExitButton]);

  const user = useUser();
  const sections = useMemo(
    () => user?.tier?.image_generator ? [...DEFAULT_SECTIONS, PictureGeneratorSection] : DEFAULT_SECTIONS,
    [user?.tier?.image_generator]
  );

  const saveDesign = async () => {
    setSaving(true);
    setSaveError('');
    try {
      const blob = await store.toBlob();
      const { id, path } = await uploadToGoogleDrive(fetch, blob, 'media.png');
      setMedia([{ id, path }]);
      closeModal();
    } catch (error) {
      setSaveError(error instanceof Error ? error.message : 'Could not save the design.');
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="flex h-dvh min-w-0 items-center justify-center p-2 sm:p-5">
      <section
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        className="polonto design-media-editor flex h-full w-full max-w-[1440px] flex-col overflow-hidden rounded-[16px] border border-newBorder bg-newBgColorInner text-textColor shadow-[0_24px_80px_-16px_rgba(20,20,23,0.4)] sm:rounded-[22px]"
      >
        <header className="flex shrink-0 items-center gap-2 border-b border-newBorder px-3 py-3 sm:gap-3 sm:px-5">
          <div aria-hidden="true" className="hidden h-10 w-10 shrink-0 items-center justify-center rounded-[12px] bg-[#FF5B1F]/10 text-[#D5481E] sm:flex">
            <DesignMediaIcon size={20} />
          </div>
          <h2 id={titleId} className="min-w-0 flex-1 text-[16px] font-semibold tracking-[-0.025em] sm:text-[20px]">
            {t('design_media', 'Design Media')}
          </h2>
          <button
            type="button"
            disabled={saving}
            onClick={saveDesign}
            className="h-10 shrink-0 rounded-[10px] bg-[#C73E13] px-3 text-[13px] font-semibold text-white transition-colors hover:bg-[#A83210] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#C73E13] disabled:cursor-wait disabled:opacity-70 sm:px-4 sm:text-[14px]"
          >
            {saving ? t('saving', 'Saving…') : t('use_this_media', 'Use this media')}
          </button>
          <button
            type="button"
            onClick={closeModal}
            aria-label={t('close_design_editor', 'Close design editor')}
            className="flex h-9 w-9 shrink-0 items-center justify-center rounded-[10px] text-textItemBlur transition-colors hover:bg-boxHover hover:text-textColor"
          >
            <CloseIcon size={18} aria-hidden="true" />
          </button>
        </header>
        {saveError && (
          <p role="alert" className="shrink-0 border-b border-newBorder bg-red-500/10 px-4 py-2 text-sm text-textColor">
            {saveError}
          </p>
        )}
        <div className="min-h-0 min-w-0 flex-1">
          <PolotnoContainer className="design-media-tools">
            <SidePanelWrap className="design-media-sidebar">
              <SidePanel store={store} sections={sections} />
            </SidePanelWrap>
            <WorkspaceWrap className="design-media-workspace">
              <Toolbar store={store} downloadButtonEnabled={false} />
              <Workspace store={store} backgroundColor="#efede9" pageBorderColor="#d6d2cb" paddingX={24} paddingY={42} />
              <div className="design-media-footer">
                <CanvasDimensions store={store} />
                <ZoomGroup store={store} />
              </div>
            </WorkspaceWrap>
          </PolotnoContainer>
        </div>
      </section>
    </div>
  );
};

export default Polonto;
