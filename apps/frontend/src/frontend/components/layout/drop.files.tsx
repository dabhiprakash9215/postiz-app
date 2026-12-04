import { useDropzone } from 'react-dropzone';
import { FC, ReactNode } from 'react';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import clsx from 'clsx';
import { useToaster } from '@gitroom/react/toaster/toaster';
export const DropFiles: FC<{
  children: ReactNode;
  className?: string;
  onDrop: (files: File[]) => void;
  disabled?: boolean;
}> = (props) => {
  const t = useT();
  const toaster = useToaster();

  const { getRootProps, isDragActive } = useDropzone({
    onDrop: (files) => {
      if (props.disabled) {
        toaster.show('Upload current in progress, please wait and then try again.', 'warning');
        return ;
      }
      props.onDrop(files);
    },
  });
  return (
    <div {...getRootProps()} className={clsx('relative', props.className)}>
      {isDragActive && (
        <div className="pointer-events-none absolute inset-0 z-[200] flex items-center justify-center rounded-[16px] border-2 border-dashed border-[#E55426] bg-newBgColorInner/95 px-5 text-center text-[17px] font-semibold text-textColor" role="status">
          {t('drop_files_to_upload', 'Drop files to upload')}
        </div>
      )}
      {props.children}
    </div>
  );
};
