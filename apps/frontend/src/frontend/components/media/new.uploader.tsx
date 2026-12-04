import { useMemo, useRef } from 'react';
// @ts-ignore
import Uppy from '@uppy/core';
// @ts-ignore
import { useFetch } from '@gitroom/helpers/utils/custom.fetch';
import { DriveMedia, uploadToGoogleDrive } from '@gitroom/react/helpers/drive.upload';
import { useVariables } from '@gitroom/react/helpers/variable.context';
import Compressor from '@uppy/compressor';
import { useToaster } from '@gitroom/react/toaster/toaster';
import { useLaunchStore } from '@gitroom/frontend/components/new-launch/store';

export class CompressionWrapper<M = any, B = any> extends Compressor<any, any> {
  override async prepareUpload(fileIDs: string[]) {
    const { files } = this.uppy.getState();

    // 1) Skip GIFs (and anything missing)
    const filteredIDs = fileIDs.filter((id) => {
      const f = files[id];
      if (!f) return false;

      const type = f.type ?? '';
      const name = (f.name ?? '').toLowerCase();
      const isGif = type === 'image/gif' || name.endsWith('.gif');

      return !isGif;
    });

    // 2) Let @uppy/compressor do its work (convert/resize/etc)
    return super.prepareUpload(filteredIDs);
  }
}

export function useUppyUploader(props: {
  onUploadSuccess: (result: DriveMedia[]) => void;
  accountId?: string;
  onStart: () => void;
  onEnd: () => void;
  allowedFileTypes: string;
}) {
  const setLocked = useLaunchStore((state) => state.setLocked);
  const toast = useToaster();
  const { disableImageCompression } = useVariables();
  const latest = useRef(props);
  latest.current = props;
  const fetch = useFetch();
  return useMemo(() => {
    // Track file order to maintain original sequence after upload
    let fileOrderIndex = 0;

    const uppy2 = new Uppy<{ addedOrder?: number }, DriveMedia>({
      autoProceed: true,
      restrictions: {
        // maxNumberOfFiles: 5,
        // allowedFileTypes: allowedFileTypes.split(','),
        maxFileSize: 1000000000, // Default 1GB, but we'll override with custom validation
      },
    });

    // check for valid file types it can be something like this image/*,video/mp4.
    // If it's an image, I need to replace image/* with image/png, image/jpeg, image/jpeg, image/gif (separately)
    uppy2.addPreProcessor((fileIDs) => {
      return new Promise<void>((resolve, reject) => {
        const files = uppy2.getFiles();
        const { allowedFileTypes } = latest.current;
        const allowedTypes = allowedFileTypes
          .split(',')
          .map((type) => type.trim());

        // Expand generic types to specific ones
        const expandedTypes = allowedTypes.flatMap((type) => {
          if (type === 'image/*') {
            return [
              'image/png',
              'image/jpeg',
              'image/jpg',
              'image/gif',
              'image/webp',
            ];
          }
          if (type === 'video/*') {
            return ['video/mp4'];
          }
          return [type];
        });

        for (const file of files) {
          if (fileIDs.includes(file.id)) {
            const fileType = file.type;

            // Check if file type is allowed
            const isAllowed = expandedTypes.some((allowedType) => {
              if (allowedType.endsWith('/*')) {
                const baseType = allowedType.replace('/*', '/');
                return fileType?.startsWith(baseType);
              }
              return fileType === allowedType;
            });

            if (!isAllowed) {
              const error = new Error(
                `File type "${fileType}" is not allowed for file "${file.name}". Allowed types: ${allowedFileTypes}`
              );
              uppy2.log(error.message, 'error');
              uppy2.info(error.message, 'error', 5000);
              toast.show(
                `File type "${fileType}" is not allowed. Allowed types: ${allowedFileTypes}`,
                'warning'
              );
              uppy2.removeFile(file.id);
              return reject(error);
            }
          }
        }

        resolve();
      });
    });

    uppy2.addPreProcessor((fileIDs) => {
      return new Promise<void>((resolve, reject) => {
        const files = uppy2.getFiles();

        for (const file of files) {
          if (fileIDs.includes(file.id)) {
            const isImage = file.type?.startsWith('image/');
            const isVideo = file.type?.startsWith('video/');

            const maxImageSize = 30 * 1024 * 1024; // 30MB
            const maxVideoSize = 1000 * 1024 * 1024; // 1GB

            if (isImage && file.size > maxImageSize) {
              const error = new Error(
                `Image file "${file.name}" is too large. Maximum size allowed is 30MB.`
              );
              uppy2.log(error.message, 'error');
              uppy2.info(error.message, 'error', 5000);
              toast.show(
                `Image file is too large. Maximum size allowed is 30MB.`
              );
              uppy2.removeFile(file.id); // Remove file from queue
              return reject(error);
            }

            if (isVideo && file.size > maxVideoSize) {
              const error = new Error(
                `Video file "${file.name}" is too large. Maximum size allowed is 1GB.`
              );
              uppy2.log(error.message, 'error');
              uppy2.info(error.message, 'error', 5000);
              toast.show(
                `Video file is too large. Maximum size allowed is 1GB.`
              );
              uppy2.removeFile(file.id); // Remove file from queue
              return reject(error);
            }
          }
        }

        resolve();
      });
    });

    uppy2.addUploader(async (fileIDs) => {
      const accountId = latest.current.accountId;
      uppy2.emit('upload-start', fileIDs.map((id) => uppy2.getFile(id)));
      for (const id of fileIDs) {
        const file = uppy2.getFile(id);
        if (!file) continue;
        try {
          const uploadStarted = Date.now();
          const body = await uploadToGoogleDrive(fetch, file.data, file.name, {
            accountId,
            mimeType: file.type,
            progress: (bytesUploaded) => uppy2.emit('upload-progress', file, {
              uploadStarted,
              bytesUploaded,
              bytesTotal: file.size,
            }),
          });
          uppy2.emit('upload-success', file, { status: 201, body, uploadURL: body.path });
        } catch (error) {
          const failure = error instanceof Error ? error : new Error('Google Drive upload failed.');
          uppy2.emit('upload-error', file, failure);
          toast.show(failure.message, 'warning');
        }
      }
    });

    if (!disableImageCompression) {
      uppy2.use(CompressionWrapper, {
        convertTypes: ['image/jpeg', 'image/png', 'image/webp'],
        maxWidth: 1000,
        maxHeight: 1000,
        quality: 1,
      });
    }
    uppy2.on('file-added', (file) => {
      uppy2.setFileMeta(file.id, { addedOrder: fileOrderIndex++ });
    });
    const unlockIfFinished = () => {
      if (Object.keys(uppy2.getState().currentUploads).length) return;
      setLocked(false);
      latest.current.onEnd();
    };
    uppy2.on('error', unlockIfFinished);
    uppy2.on('upload', () => {
      setLocked(true);
      latest.current.onStart();
    });
    uppy2.on('complete', (result) => {
      const files = [...(result.successful || [])].sort(
        (a, b) => Number(a.meta.addedOrder) - Number(b.meta.addedOrder)
      );
      for (const file of [...files, ...(result.failed || [])]) {
        uppy2.removeFile(file.id);
      }
      unlockIfFinished();
      const uploaded = files.flatMap((file) => file.response?.body ? [file.response.body] : []);
      if (uploaded.length) {
        latest.current.onUploadSuccess(uploaded);
      }
    });
    return uppy2;
  }, []);
}
