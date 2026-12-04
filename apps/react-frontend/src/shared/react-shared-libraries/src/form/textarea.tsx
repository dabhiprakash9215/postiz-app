'use client';

import { DetailedHTMLProps, FC, InputHTMLAttributes, useMemo } from 'react';
import clsx from 'clsx';
import { useFormContext } from 'react-hook-form';
import { TranslatedLabel } from '../translation/translated-label';

export const Textarea: FC<
  DetailedHTMLProps<
    InputHTMLAttributes<HTMLTextAreaElement>,
    HTMLTextAreaElement
  > & {
    error?: any;
    disableForm?: boolean;
    label: string;
    name: string;
    translationKey?: string;
    translationParams?: Record<string, string | number>;
  }
> = (props) => {
  const {
    label,
    className,
    disableForm,
    error,
    translationKey,
    translationParams,
    ...rest
  } = props;
  const form = useFormContext();
  const err = useMemo(() => {
    if (error) return error;
    if (!form || !form.formState.errors[props?.name!]) return;
    return form?.formState?.errors?.[props?.name!]?.message! as string;
  }, [form?.formState?.errors?.[props?.name!]?.message, error]);
  return (
    <div
      className={clsx(
        'flex flex-col gap-[6px]',
        props.disabled && 'opacity-50'
      )}
    >
      {!!label && (
        <div className="text-[13px] font-[600] text-textColor/90">
          <TranslatedLabel
            label={label}
            translationKey={translationKey}
            translationParams={translationParams}
          />
        </div>
      )}
      <textarea
        {...(disableForm ? {} : form.register(props.name))}
        className={clsx(
          'bg-newBgColorInner min-h-[140px] p-[14px] outline-none border-newTableBorder border rounded-[10px] text-[14px] text-textColor placeholder:text-textItemBlur/70 transition-all duration-150 focus:border-[#FF5B1F] focus:ring-2 focus:ring-[#FF5B1F]/15 shadow-[0_1px_2px_rgba(20,20,23,0.03)]',
          className
        )}
        {...rest}
      />
      <div className="text-red-500 text-[12px] min-h-[16px]">
        {err || <>&nbsp;</>}
      </div>
    </div>
  );
};
