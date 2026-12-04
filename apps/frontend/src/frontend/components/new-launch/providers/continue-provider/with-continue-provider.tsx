'use client';

import { FC, ReactNode, useCallback, useMemo, useState } from 'react';
import useSWR from 'swr';
import clsx from 'clsx';
import { Button } from '@gitroom/react/form/button';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import { useCustomProviderFunction } from '@gitroom/frontend/components/launches/helpers/use.custom.provider.function';

const SWR_OPTIONS = {
  refreshWhenHidden: false,
  refreshWhenOffline: false,
  revalidateOnFocus: false,
  revalidateIfStale: false,
  revalidateOnMount: true,
  revalidateOnReconnect: false,
  refreshInterval: 0,
};

export interface ContinueProviderProps {
  onSave: (data: any) => Promise<void>;
  existingId: string[];
  initialData?: any[];
  isSaving?: boolean;
  // Shows a "Back to Postiz" button in the empty state — used by the
  // full-page OAuth landing flow, which has no dialog to close
  onBack?: () => void;
}

export interface EmptyStateMessage {
  key: string;
  text: string;
}

export interface DisabledItemMessage {
  caption: EmptyStateMessage;
  tooltip: EmptyStateMessage;
}

export interface ContinueProviderConfig<TItem, TSelection> {
  endpoint: string;
  swrKey: string;
  titleKey: string;
  titleDefault: string;
  multiSelect?: boolean;
  emptyStateMessages: EmptyStateMessage[];
  // Returns why an item can't be selected (rendered muted with a caption
  // and an info tooltip), or undefined when it is selectable
  getDisabledMessage?: (item: TItem) => DisabledItemMessage | undefined;
  getSelectionValue: (item: TItem) => TSelection;
  transformSaveData: (selection: TSelection) => any;
  renderItem: (item: TItem, isSelected: boolean) => ReactNode;
  isSelected: (item: TItem, selection: TSelection | null) => boolean;
  getItemId: (item: TItem) => string;
}

export function withContinueProvider<TItem, TSelection>(
  config: ContinueProviderConfig<TItem, TSelection>
): FC<ContinueProviderProps> {
  const {
    endpoint,
    swrKey,
    titleKey,
    titleDefault,
    multiSelect,
    emptyStateMessages,
    getDisabledMessage,
    getSelectionValue,
    transformSaveData,
    renderItem,
    isSelected,
    getItemId,
  } = config;

  return function ContinueProviderComponent(props: ContinueProviderProps) {
    const { onSave, existingId, initialData, isSaving, onBack } = props;
    const call = useCustomProviderFunction();
    const t = useT();
    const [selection, setSelection] = useState<TSelection | null>(null);
    const [multiSelection, setMultiSelection] = useState<string[]>([]);

    const loadData = useCallback(async () => {
      // Skip fetch if initial data was provided
      if (initialData) {
        return initialData;
      }
      try {
        return await call.get(endpoint);
      } catch (e) {
        // Handle error silently
      }
    }, [initialData]);

    const { data, isLoading } = useSWR(
      initialData ? null : swrKey,
      loadData,
      SWR_OPTIONS
    );

    const resolvedData = initialData || (Array.isArray(data) ? data : []);

    const filteredData = useMemo(() => {
      return (
        (resolvedData as TItem[])?.filter(
          (item) => !existingId.includes(getItemId(item))
        ) || []
      );
    }, [resolvedData, existingId]);

    const handleSelect = useCallback(
      (item: TItem) => () => {
        if (multiSelect) {
          const id = getItemId(item);
          setMultiSelection((prev) =>
            prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]
          );
          return;
        }
        setSelection(getSelectionValue(item));
      },
      [multiSelect]
    );

    const selectableIds = useMemo(
      () =>
        filteredData
          .filter((item) => !getDisabledMessage?.(item))
          .map((item) => getItemId(item)),
      [filteredData]
    );

    const handleSelectAll = useCallback(() => {
      if (!multiSelect) return;
      setMultiSelection((prev) =>
        prev.length === selectableIds.length ? [] : selectableIds
      );
    }, [multiSelect, selectableIds]);

    const handleSave = useCallback(async () => {
      if (multiSelect) {
        if (multiSelection.length > 0) {
          await onSave({ pages: multiSelection });
        }
        return;
      }
      if (selection) {
        await onSave(transformSaveData(selection));
      }
    }, [onSave, selection, multiSelect, multiSelection]);

    const hasDisabled = useMemo(
      () => filteredData.some((item) => !!getDisabledMessage?.(item)),
      [filteredData]
    );

    if (!isLoading && !resolvedData?.length) {
      return (
        <div className="text-center flex flex-col justify-center items-center text-[18px] leading-[26px] h-[300px]">
          {emptyStateMessages.map((msg, index) => (
            <span key={msg.key}>
              {t(msg.key, msg.text)}
              {index < emptyStateMessages.length - 1 && (
                <>
                  <br />
                  <br />
                </>
              )}
            </span>
          ))}
          {!!onBack && (
            <div className="mt-[24px]">
              <Button type="button" onClick={onBack}>
                {t('back_to_postiz', 'Back to Socialite')}
              </Button>
            </div>
          )}
        </div>
      );
    }

    return (
      <div className="flex flex-col gap-[20px]">
        <div className="flex items-center justify-between gap-[8px]">
          <div className="text-[12px] font-[700] uppercase tracking-wider text-textItemBlur">
            {t(titleKey, titleDefault)}
          </div>
          {multiSelect && selectableIds.length > 1 && (
            <button
              type="button"
              onClick={handleSelectAll}
              className="text-[12px] font-[600] text-[#FF5B1F] hover:text-[#E84B14] cursor-pointer transition-colors"
            >
              {multiSelection.length === selectableIds.length
                ? t('deselect_all', 'Deselect All')
                : t('select_all', `Select All (${selectableIds.length})`)}
            </button>
          )}
        </div>
        <div
          className={clsx(
            'grid justify-items-center select-none gap-[12px]',
            filteredData.length === 1
              ? 'grid-cols-1 max-w-[260px] mx-auto w-full'
              : filteredData.length === 2
              ? 'grid-cols-2'
              : 'grid-cols-2 sm:grid-cols-3'
          )}
        >
          {filteredData.map((item) => {
            const disabled = getDisabledMessage?.(item);
            const selected = multiSelect
              ? multiSelection.includes(getItemId(item))
              : isSelected(item, selection);
            return (
              <div
                key={getItemId(item)}
                className={clsx(
                  'relative flex flex-col items-center justify-center w-full text-center gap-[12px] border p-[18px] rounded-[16px] transition-all duration-150 [&_img]:w-[64px] [&_img]:h-[64px] [&_img]:rounded-full [&_img]:object-cover [&_img]:mx-auto [&_img]:border [&_img]:border-newBorder [&_img]:shadow-sm font-[600] text-[14px] text-btnText',
                  disabled
                    ? 'opacity-50 cursor-not-allowed bg-newBgColor border-newBorder'
                    : 'cursor-pointer',
                  !disabled &&
                    !selected &&
                    'bg-newBgColor border-newBorder hover:border-[#FF5B1F]/45 hover:bg-boxHover',
                  selected &&
                    'bg-boxFocused border-[#FF5B1F] ring-2 ring-[#FF5B1F]/15 shadow-[0_6px_20px_-6px_rgba(255,91,31,0.28)]'
                )}
                onClick={disabled ? undefined : handleSelect(item)}
              >
                {selected && (
                  <div className="absolute top-[10px] end-[10px] w-[20px] h-[20px] rounded-full bg-[#FF5B1F] text-white flex items-center justify-center shadow-sm">
                    <svg width="12" height="12" viewBox="0 0 12 12" fill="none">
                      <path
                        d="M2.5 6L5 8.5L9.5 3.5"
                        stroke="currentColor"
                        strokeWidth="1.8"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      />
                    </svg>
                  </div>
                )}
                {renderItem(item, selected)}
                {!!disabled && (
                  <div className="flex items-center justify-center gap-[6px] text-[12px]">
                    <span>
                      {t(disabled.caption.key, disabled.caption.text)}
                    </span>
                    <button
                      type="button"
                      className="cursor-pointer"
                      data-tooltip-id="tooltip"
                      data-tooltip-place="bottom"
                      data-tooltip-content={t(
                        disabled.tooltip.key,
                        disabled.tooltip.text
                      )}
                    >
                      <svg
                        xmlns="http://www.w3.org/2000/svg"
                        width="16"
                        height="16"
                        viewBox="0 0 24 24"
                        fill="none"
                        stroke="currentColor"
                        strokeWidth="2"
                        strokeLinecap="round"
                        strokeLinejoin="round"
                      >
                        <circle cx="12" cy="12" r="10" />
                        <line x1="12" y1="16" x2="12" y2="12" />
                        <line x1="12" y1="8" x2="12.01" y2="8" />
                      </svg>
                    </button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
        <div className="flex items-center gap-[10px] pt-[4px]">
          {!!onBack && hasDisabled && (
            <Button
              type="button"
              secondary={true}
              className="!rounded-full !h-[46px] !px-[20px]"
              onClick={onBack}
            >
              {t('back_to_postiz', 'Back to Socialite')}
            </Button>
          )}
          <Button
            disabled={
              (multiSelect ? multiSelection.length === 0 : !selection) ||
              isSaving
            }
            loading={isSaving}
            onClick={handleSave}
            className="flex-1 !rounded-full !h-[46px] text-[14.5px] font-[600] shadow-[0_6px_18px_-4px_rgba(255,91,31,0.45)]"
          >
            {multiSelect && multiSelection.length > 1
              ? t('connect_channels', `Connect ${multiSelection.length} Channels`)
              : t('save', 'Connect Channel')}
          </Button>
        </div>
      </div>
    );
  };
}
