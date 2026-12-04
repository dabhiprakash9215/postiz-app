import { FC } from 'react';
import SafeImage from '@gitroom/react/helpers/safe.image';

export const Testimonial: FC<{
  picture: string;
  name: string;
  description: string;
  content: any;
}> = ({ content, description, name, picture }) => {
  return (
    <div className="rounded-[18px] w-full flex flex-col gap-[14px] p-[20px] bg-newBgColorInner border border-newBorder shadow-card text-btnText">
      {/* Header */}
      <div className="flex items-center gap-[12px] min-w-0">
        <div className="w-[38px] h-[38px] rounded-full overflow-hidden shrink-0 ring-2 ring-boxFocused">
          <SafeImage src={picture} alt={name} width={38} height={38} />
        </div>

        <div className="flex flex-col min-w-0">
          <div className="text-[15px] font-[700] text-btnText truncate">
            {name}
          </div>
          <div className="text-[12px] font-[500] text-textItemBlur truncate">
            {description}
          </div>
        </div>
      </div>

      {/* Content */}
      <div className="text-[13px] leading-[1.6] font-[400] text-btnText/85 whitespace-pre-line w-full min-w-0">
        {typeof content === 'string' ? content.replace(/\\n/g, '\n') : content}
      </div>
    </div>
  );
};
