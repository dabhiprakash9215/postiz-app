'use client';

import { FC, useEffect, useState } from 'react';
import { useCustomProviderFunction } from '@gitroom/frontend/components/launches/helpers/use.custom.provider.function';
import { Select } from '@gitroom/react/form/select';
import { useSettings } from '@gitroom/frontend/components/launches/helpers/use.values';
import { useT } from '@gitroom/react/translation/get.transation.service.client';

export const WhopCompanySelect: FC<{
  name: string;
  onChange: (event: {
    target: {
      value: string;
      name: string;
    };
  }) => void;
}> = (props) => {
  const { onChange, name } = props;
  const t = useT();
  const customFunc = useCustomProviderFunction();
  const [companies, setCompanies] = useState<{ id: string; name: string }[]>();
  const [loadFailed, setLoadFailed] = useState(false);
  const { getValues } = useSettings();
  const [currentCompany, setCurrentCompany] = useState<string | undefined>();
  const onChangeInner = (event: {
    target: {
      value: string;
      name: string;
    };
  }) => {
    setCurrentCompany(event.target.value);
    onChange(event);
  };
  useEffect(() => {
    let active = true;
    customFunc.get('companies').then((data) => {
      if (!active) return;
      if (Array.isArray(data)) setCompanies(data);
      else setLoadFailed(true);
    }).catch(() => {
      if (active) setLoadFailed(true);
    });
    const settings = getValues()[props.name];
    if (settings) {
      setCurrentCompany(settings);
    }
    return () => { active = false; };
  }, []);
  if (loadFailed) {
    return <p role="alert">Could not load Whop companies.</p>;
  }
  if (!companies) {
    return null;
  }
  if (!companies.length) {
    return <p>No Whop companies found.</p>;
  }
  return (
    <Select
      name={name}
      label="Select Company"
      onChange={onChangeInner}
      value={currentCompany}
    >
      <option value="">{t('select_1', '--Select--')}</option>
      {companies.map((company) => (
        <option key={company.id} value={company.id}>
          {company.name}
        </option>
      ))}
    </Select>
  );
};
