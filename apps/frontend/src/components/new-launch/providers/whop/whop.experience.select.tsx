'use client';

import { FC, useEffect, useState } from 'react';
import { useCustomProviderFunction } from '@gitroom/frontend/components/launches/helpers/use.custom.provider.function';
import { Select } from '@gitroom/react/form/select';
import { useSettings } from '@gitroom/frontend/components/launches/helpers/use.values';
import { useT } from '@gitroom/react/translation/get.transation.service.client';
import { useWatch } from 'react-hook-form';

export const WhopExperienceSelect: FC<{
  name: string;
  companyId: string | undefined;
  onChange: (event: {
    target: {
      value: string;
      name: string;
    };
  }) => void;
}> = (props) => {
  const { onChange, name, companyId } = props;
  const t = useT();
  const customFunc = useCustomProviderFunction();
  const [experiences, setExperiences] = useState<{ id: string; name: string }[]>();
  const [loadFailed, setLoadFailed] = useState(false);
  const { control } = useSettings();
  const currentExperience = useWatch({ control, name });
  useEffect(() => {
    setExperiences(undefined);
    setLoadFailed(false);
    if (!companyId) {
      return;
    }
    let active = true;
    customFunc
      .get('experiences', { id: companyId })
      .then((data) => {
        if (!active) return;
        if (Array.isArray(data)) setExperiences(data);
        else setLoadFailed(true);
      }).catch(() => {
        if (active) setLoadFailed(true);
      });
    return () => { active = false; };
  }, [companyId]);
  if (loadFailed) {
    return <p role="alert">Could not load Whop forums.</p>;
  }
  if (!companyId || !experiences) {
    return null;
  }
  if (!experiences.length) {
    return <p>No forums found for this company.</p>;
  }
  return (
    <Select
      name={name}
      label="Select Forum"
      onChange={onChange}
      value={currentExperience || ''}
    >
      <option value="">{t('select_1', '--Select--')}</option>
      {experiences.map((experience) => (
        <option key={experience.id} value={experience.id}>
          {experience.name}
        </option>
      ))}
    </Select>
  );
};
