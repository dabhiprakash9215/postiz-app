import { FC, useEffect } from 'react';
import { useNavigate } from 'react-router-dom';
export const Redirect: FC<{
  url: string;
  delay: number;
}> = (props) => {
  const { url, delay } = props;
  const navigate = useNavigate();
  useEffect(() => {
    const timer = window.setTimeout(() => {
      navigate(url);
    }, delay);
    return () => window.clearTimeout(timer);
  }, [delay, navigate, url]);
  return null;
};
