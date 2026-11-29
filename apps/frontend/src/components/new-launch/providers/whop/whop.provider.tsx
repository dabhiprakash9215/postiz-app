'use client';

import {
  PostComment,
  withProvider,
} from '@gitroom/frontend/components/new-launch/providers/high.order.provider';
import { WhopDto } from '@gitroom/nestjs-libraries/dtos/posts/providers-settings/whop.dto';
import { Input } from '@gitroom/react/form/input';
import { useSettings } from '@gitroom/frontend/components/launches/helpers/use.values';
import { WhopCompanySelect } from '@gitroom/frontend/components/new-launch/providers/whop/whop.company.select';
import { WhopExperienceSelect } from '@gitroom/frontend/components/new-launch/providers/whop/whop.experience.select';
import { FC, useState } from 'react';

const WhopSettings: FC = () => {
  const form = useSettings();
  const [selectedCompany, setSelectedCompany] = useState<string | undefined>(
    form.getValues().company
  );
  const companyRegister = form.register('company');
  const onCompanyChange = (event: {
    target: { value: string; name: string };
  }) => {
    if (event.target.value !== selectedCompany) {
      form.setValue('experience', '', { shouldDirty: true });
    }
    setSelectedCompany(event.target.value);
    companyRegister.onChange(event);
  };

  return (
    <div>
      <WhopCompanySelect {...companyRegister} onChange={onCompanyChange} />
      <WhopExperienceSelect
        {...form.register('experience')}
        companyId={selectedCompany}
      />
      <Input label="Title (optional)" {...form.register('title')} />
    </div>
  );
};

const whopSettings: Parameters<typeof withProvider>[0] = {
  postComment: PostComment.COMMENT,
  minimumCharacters: [],
  SettingsComponent: WhopSettings,
  dto: WhopDto,
  maximumCharacters: 50000,
};

export const FixedWhopProvider = withProvider({ ...whopSettings, comments: false, dto: undefined, maximumCharacters: 15000 });

export default withProvider(whopSettings);
