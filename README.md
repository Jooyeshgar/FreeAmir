<div dir="rtl">

# امیر: نرم‌افزار آزاد حسابداری و ERP ایرانی

**[English version](README.en.md)**

**وضعیت پروژه:** امیر در حال توسعه فعال است و هنوز برای استفاده عملیاتی بدون بررسی و تست مستقل توصیه نمی‌شود. پیش از استفاده در محیط Production، بخش‌های مورد نیاز خود را با داده آزمایشی بررسی کنید.

## معرفی

**امیر** یک نرم‌افزار متن باز حسابداری و ERP برای کسب‌وکارهای ایرانی است. تمرکز پروژه روی حسابداری دوبل، فاکتور فروش و خرید، مدیریت کالا و بهای تمام‌شده، عملیات سال مالی، حضور و غیاب، حقوق و دستمزد، و انطباق با الزامات مالیاتی ایران از جمله سامانه مودیان است.

### جایگزین نرم‌افزارهای تجاری

امیر به عنوان جایگزینی **رایگان و متن باز** برای نرم‌افزارهای تجاری حسابداری ایرانی طراحی شده است:

- **ERP متن باز ایرانی** با پشتیبانی از چند شرکت و چند سال مالی
- **نرم‌افزار حسابداری رایگان** بدون هزینه مجوز یا اشتراک
- **سامانه مودیان متن باز** با اتصال کامل به سامانه مودیان مالیاتی ایران


## ویژگی‌های اصلی

| دسته‌بندی | قابلیت‌ها |
|---|---|
| **حسابداری مالی** | حسابداری دوبل، ثبت‌های روزنامه، دفتر کل، ترازنامه، سود و زیان |
| **فروش و خرید** | مشتریان، تأمین‌کنندگان، فاکتور فروش و خرید، برگشت از فروش و خرید |
| **انبارداری** | مدیریت انبار، پیگیری موجودی، بهای تمام‌شده میانگین موزون |
| **منابع انسانی** | کارکنان، حضور و غیاب، حقوق و دستمزد، فیش حقوقی |
| **مالیات** | اتصال به سامانه مودیان، گزارش‌های مالیاتی |
| **مدیریت** | چند شرکت، چند سال مالی، نقش‌ها و دسترسی‌ها |
| **هوش مصنوعی و MCP** | دستیار چت جریانی داخلی (۱۵ سرویس‌دهنده از جمله Ollama محلی)، دستیار راه‌اندازی شرکت با تأیید دستی، سلف‌سرویس کارکنان و سرور MCP با ۴۱ ابزار و مجوز دولایه |


## نصب سریع


### ۱. فایل exe - ویندوز  (آزمایش سریع برای محیط عملیاتی توصیه نمی‌شود)

دانلود فایل ویندوزی از بخش  [ریلیز ها](https://github.com/Jooyeshgar/FreeAmir/releases/)

### ۲. Docker تک‌دستوری (آزمایش سریع برای محیط عملیاتی توصیه نمی‌شود)

```bash
docker run -d --name freeamir -p 80:80 ghcr.io/jooyeshgar/freeamir-all-in-one:latest
```

برنامه پس از اجرا در http://localhost در دسترس است.

### ۳. Docker Compose (محیط عملیاتی)

```bash
mkdir freeamir && cd freeamir
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/docker-compose.prebuilt.yml
curl -O https://raw.githubusercontent.com/Jooyeshgar/FreeAmir/main/docker/production/.env.example
cp docker-compose.prebuilt.yml docker-compose.yml
cp .env.example .env
# فایل .env را ویرایش کنید
docker compose up -d
```

> راهنمای کامل نصب در [docs/deployment/INSTALLATION.md](docs/deployment/INSTALLATION.md) قرار دارد.

### اطلاعات ورود پیش‌فرض

| ایمیل | نقش‌ها |
|---|---|
| `admin@example.com` | مدیر کل |
| `accountant@example.com` | حسابدار |
| `seller@example.com` | فروشنده |
| `warehouse@example.com` | انباردار |

رمز عبور تمام حساب‌ها: `password`


## توسعه

### راه‌اندازی با Laravel Sail

```bash
sail up -d
sail artisan test
sail npm run dev
```

پیش از تغییر در منطق حسابداری، [راهنمای برنامه‌نویس](docs/developer/README.md) را بخوانید. تغییرات اثرگذار بر محاسبات مالی باید تست داشته باشند.


## مستندات

| بخش | فارسی | English |
|---|---|---|
| ویژگی‌ها | [features.md](docs/product/features.md) | [features.en.md](docs/product/features.en.md) |
| مقایسه | [comparison.md](docs/product/comparison.md) | [comparison.en.md](docs/product/comparison.en.md) |
| سوالات متداول | [faq.md](docs/product/faq.md) | [faq.en.md](docs/product/faq.en.md) |
| نقشه راه | [roadmap.md](docs/product/roadmap.md) | [roadmap.en.md](docs/product/roadmap.en.md) |
| نمایشگاه | [screenshots.md](docs/product/screenshots.md) | [screenshots.en.md](docs/product/screenshots.en.md) |
| فهرست مستندات | [docs/menu/documentation.md](docs/menu/documentation.md) | [docs/menu/documentation.en.md](docs/menu/documentation.en.md) |
| راهنمای نصب | [docs/deployment/INSTALLATION.md](docs/deployment/INSTALLATION.md) | [docs/deployment/INSTALLATION.en.md](docs/deployment/INSTALLATION.en.md) |
| راهنمای استفاده‌کنندگان | [docs/menu/documentation.md](docs/menu/documentation.md) | [docs/menu/documentation.en.md](docs/menu/documentation.en.md) |
| مدیریت منابع انسانی | [docs/hr/README.md](docs/hr/README.md) | [docs/hr/README.en.md](docs/hr/README.en.md) |
| مفاهیم حسابداری | [docs/accounting/README.md](docs/accounting/README.md) | [docs/accounting/README.en.md](docs/accounting/README.en.md) |
| دستیار هوشمند حسابداری | [ai-assistant.md](docs/management/system/ai-assistant/ai-assistant.md) | [ai-assistant.en.md](docs/management/system/ai-assistant/ai-assistant.en.md) |
| تنظیمات هوش مصنوعی و مصرف | [ai-settings.md](docs/management/system/ai-settings/ai-settings.md) | [ai-settings.en.md](docs/management/system/ai-settings/ai-settings.en.md) |
| توکن های API برای MCP | [api-tokens.md](docs/management/system/api-tokens/api-tokens.md) | [api-tokens.en.md](docs/management/system/api-tokens/api-tokens.en.md) |
| مرجع فنی سرور MCP | [docs/developer/mcp.md](docs/developer/mcp.md) | [docs/developer/mcp.en.md](docs/developer/mcp.en.md) |
| راهنمای برنامه‌نویس | [docs/developer/README.md](docs/developer/README.md) | [docs/developer/README.en.md](docs/developer/README.en.md) |


## مشارکت

از مشارکت در امیر استقبال می‌کنیم. برای گزارش باگ، پیشنهاد قابلیت و Pull Request، [CONTRIBUTING.md](CONTRIBUTING.md) را ببینید.

### انواع مشارکت

- **گزارش باگ:** از قسمت Issues گیت‌هاب استفاده کنید
- **پیشنهاد ویژگی:** ابتدا یک Issue با برچسب feature request ایجاد کنید
- **ارسال PR:** فورک، branch جدید، تست و ارسال Pull Request


## نقشه راه

- [x] حسابداری دوبل
- [x] فاکتور فروش و خرید
- [x] انبارداری و بهای تمام‌شده
- [x] حضور و غیاب
- [x] حقوق و دستمزد
- [x] چند شرکت
- [x] چند سال مالی
- [x] اتصال کامل سامانه مودیان
- [ ] نقش‌های اختصاصی شرکت
- [ ] فرآیندهای تأیید
- [x] گزارش فعالیت‌ها (Activity Logs)
- [x] سرور MCP (۴۱ ابزار با مجوز دولایه و کانال `mcp`)
- [x] دستیار هوش مصنوعی داخلی وب (چت جریانی، آنبوردینگ و سلف‌سرویس کارکنان)
- [ ] گسترش API (REST)
- [ ] پشتیبانی موبایل / PWA


## سوالات متداول

**آیا امیر واقعاً رایگان است؟**
بله. امیر تحت مجوز GPL-3 منتشر شده و بدون هزینه مجوز یا اشتراک است.

**آیا می‌توانم آن را روی سرور خودم میزبانی کنم؟**
بله. امیر برای خود-میزبانی (self-hosted) طراحی شده و داده‌ها کاملاً در اختیار شماست.

**آیا از سامانه مودیان پشتیبانی می‌کند؟**
بله. امیر از سامانه مودیان پشتیبانی می‌کند. هر شرکت می‌تواند گواهی و کلید خصوصی خود را تنظیم کند. [راهنمای سامانه مودیان](docs/invoices/sells/moadian-histories/how-to-use-moadian.md)

**آیا از چند شرکت پشتیبانی می‌کند؟**
بله. امیر از چند شرکت با سال‌های مالی مستقل پشتیبانی می‌کند.

**آیا از حقوق و دستمزد پشتیبانی می‌کند؟**
بله. محاسبه حقوق، حضور و غیاب، فیش حقوقی و گزارش‌ها شامل می‌شود.

**آیا داده‌های مالی در قابلیت هوش مصنوعی به بیرون ارسال می‌شوند؟**
اگر مدیر کل از سرویس‌دهنده‌های ابری (مانند OpenAI، Anthropic یا Gemini) استفاده کند، متن پیام و خروجی ابزارهای مجاز برای تولید پاسخ به آن سرویس‌دهنده ارسال می‌شود. برای نگهداری داده‌ها در شبکه داخلی می‌توان از **Ollama (محلی)** یا یک سرویس **OpenAI-Compatible** خود-میزبان استفاده کرد. همچنین فاکتورها و اسناد ایجادشده توسط دستیار پیش‌نویس می‌مانند، سقف روزانه توکن و RPM اعمال می‌شود و مبلغ فیش حقوقی در چت کارکنان نمایش داده نمی‌شود.

**آیا آماده استفاده عملیاتی است؟**
امیر در حال توسعه فعال است. پیش از استفاده عملیاتی، با داده آزمایشی بررسی کنید.


## مجوز

این پروژه تحت مجوز GPL-3 منتشر شده است. جزئیات در [LICENSE](LICENSE) قرار دارد.

</div>
