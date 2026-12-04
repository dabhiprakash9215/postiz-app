import { useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { FC, useEffect } from 'react';
import { newDayjs } from '@/components/layout/set.timezone';
export const IntegrationRedirectComponent: FC = () => {
  const offset = newDayjs().utcOffset();
  const { pathname } = useLocation();
  const [searchParams] = useSearchParams();
  const navigate = useNavigate();
  const newUrl = `${pathname}/continue?${searchParams.toString()}&timezone=${offset}`;
  useEffect(() => {
    navigate(newUrl);
  }, [newUrl]);
  return null;
};
