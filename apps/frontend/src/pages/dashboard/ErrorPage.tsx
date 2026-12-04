export default function ErrorPage() {
  return (
    <div className="flex items-center justify-center min-h-[400px] text-newTextColor">
      <div className="text-center">
        <h2 className="text-[20px] font-[600]">Something went wrong</h2>
        <p className="text-[14px] text-textItemBlur mt-2">Please try again later.</p>
      </div>
    </div>
  );
}
