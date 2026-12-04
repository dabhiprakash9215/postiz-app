import type { useFetch } from '@gitroom/helpers/utils/custom.fetch';

export type DriveMedia = { id: string; path: string; name: string };

async function json<T>(response: Response): Promise<T> {
  const data = await response.json().catch(() => ({}));
  if (!response.ok) {
    throw new Error(data.message || 'Google Drive upload could not be saved.');
  }
  return data;
}

export async function uploadToGoogleDrive(
  api: ReturnType<typeof useFetch>,
  file: Blob,
  name: string,
  options: { accountId?: string; mimeType?: string; progress?: (loaded: number) => void } = {}
): Promise<DriveMedia> {
  const detectedType = options.mimeType || file.type;
  const mimeType = detectedType === 'image/jpg' ? 'image/jpeg' : detectedType;
  const { uploadId, url } = await json<{ uploadId: string; url: string }>(
    await api('/media/drive/uploads', {
      method: 'POST',
      body: JSON.stringify({
        name,
        size: file.size,
        mimeType,
        accountId: options.accountId,
      }),
    })
  );
  const session = new URL(url);
  if (
    session.origin !== 'https://www.googleapis.com' ||
    session.pathname !== '/upload/drive/v3/files'
  ) {
    throw new Error('Google Drive returned an invalid upload link.');
  }

  const fileId = await new Promise<string>((resolve, reject) => {
    // The resumable session is authorized by Google. The browser sends only
    // the file to this URL, with no Socialite session or Google account token.
    const upload = new XMLHttpRequest();
    upload.open('PUT', session.href);
    upload.responseType = 'json';
    upload.setRequestHeader('Content-Type', mimeType);
    upload.upload.onprogress = ({ loaded }) => options.progress?.(loaded);
    upload.onload = () => {
      const id = upload.response?.id;
      if (upload.status >= 200 && upload.status < 300 && id) {
        resolve(id);
        return;
      }
      reject(new Error(upload.response?.error?.message || 'Google Drive could not accept the file. Check your storage and try again.'));
    };
    upload.onerror = () => reject(new Error('Could not reach Google Drive. Check your connection and try again.'));
    upload.onabort = () => reject(new Error('Google Drive upload was cancelled.'));
    upload.send(file);
  });

  return json<DriveMedia>(
    await api(`/media/drive/uploads/${uploadId}`, {
      method: 'POST',
      body: JSON.stringify({ fileId }),
    })
  );
}
