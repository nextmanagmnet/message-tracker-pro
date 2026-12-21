import i18n from "i18next";
import { initReactI18next } from "react-i18next";
import enCommon from "./locales/en/common.json";
import arCommon from "./locales/ar/common.json";
import enFeatures from "./locales/en/features.json";
import arFeatures from "./locales/ar/features.json";
import enLanding from "./locales/en/landing.json";
import arLanding from "./locales/ar/landing.json";
import enAgencyLinks from "./locales/en/agencylinks.json";
import arAgencyLinks from "./locales/ar/agencylinks.json";
import enWallet from "./locales/en/wallet.json";
import arWallet from "./locales/ar/wallet.json";
import enTopup from "./locales/en/topup.json";
import arTopup from "./locales/ar/topup.json";
import enLaunch from "./locales/en/launch.json";
import arLaunch from "./locales/ar/launch.json";
import enAudiences from "./locales/en/audiences.json";
import arAudiences from "./locales/ar/audiences.json";
import enOptimizer from "./locales/en/optimizer.json";
import arOptimizer from "./locales/ar/optimizer.json";
import enInbox from "./locales/en/inbox.json";
import arInbox from "./locales/ar/inbox.json";
import enWeekly from "./locales/en/weekly.json";
import arWeekly from "./locales/ar/weekly.json";
import enTone from "./locales/en/tone.json";
import arTone from "./locales/ar/tone.json";
import enDelivery from "./locales/en/delivery.json";
import arDelivery from "./locales/ar/delivery.json";

import enStudio from "./locales/en/studio.json";
import arStudio from "./locales/ar/studio.json";
import enStudioSetup from "./locales/en/studioSetup.json";
import arStudioSetup from "./locales/ar/studioSetup.json";
import enStudioBrand from "./locales/en/studioBrand.json";
import arStudioBrand from "./locales/ar/studioBrand.json";
import enAdmin from "./locales/en/admin.json";
import arAdmin from "./locales/ar/admin.json";
import enStudioCore from "./locales/en/studioCore.json";
import arStudioCore from "./locales/ar/studioCore.json";
import enStudioWeek from "./locales/en/studioWeek.json";
import arStudioWeek from "./locales/ar/studioWeek.json";
import enStudioCreate from "./locales/en/studioCreate.json";
import arStudioCreate from "./locales/ar/studioCreate.json";
import enStudioLibrary from "./locales/en/studioLibrary.json";
import arStudioLibrary from "./locales/ar/studioLibrary.json";
import enStudioResults from "./locales/en/studioResults.json";
import arStudioResults from "./locales/ar/studioResults.json";
import enStudioAccounts from "./locales/en/studioAccounts.json";
import arStudioAccounts from "./locales/ar/studioAccounts.json";
import enStudioPlan from "./locales/en/studioPlan.json";
import arStudioPlan from "./locales/ar/studioPlan.json";
import enStudioVideo from "./locales/en/studioVideo.json";
import arStudioVideo from "./locales/ar/studioVideo.json";
import enStudioUgc from "./locales/en/studioUgc.json";
import arStudioUgc from "./locales/ar/studioUgc.json";
import enStudioPromote from "./locales/en/studioPromote.json";
import arStudioPromote from "./locales/ar/studioPromote.json";
import enLegal from "./locales/en/legal.json";
import arLegal from "./locales/ar/legal.json";
import enStudioCampaigns from "./locales/en/studioCampaigns.json";
import arStudioCampaigns from "./locales/ar/studioCampaigns.json";
import enStudioBrandAi from "./locales/en/studioBrandAi.json";
import arStudioBrandAi from "./locales/ar/studioBrandAi.json";
import enAdminReview from "./locales/en/adminReview.json";
import arAdminReview from "./locales/ar/adminReview.json";
import enAdminUsage from "./locales/en/adminUsage.json";
import arAdminUsage from "./locales/ar/adminUsage.json";

export type Language = "en" | "ar";

const LANG_KEY = "wob-lang";

function readSavedLanguage(): Language {
  try {
    return localStorage.getItem(LANG_KEY) === "ar" ? "ar" : "en";
  } catch {
    return "en";
  }
}

function applyDocumentLanguage(lang: Language) {
  const root = document.documentElement;
  root.lang = lang;
  root.dir = lang === "ar" ? "rtl" : "ltr";
}

const initial = readSavedLanguage();
applyDocumentLanguage(initial);

i18n.use(initReactI18next).init({
  resources: {
    en: {
      common: enCommon,
      studio: enStudio,
      studioSetup: enStudioSetup,
      studioBrand: enStudioBrand,
      admin: enAdmin,
      studioCore: enStudioCore,
      studioWeek: enStudioWeek,
      studioCreate: enStudioCreate,
      studioLibrary: enStudioLibrary,
      studioResults: enStudioResults,
      studioAccounts: enStudioAccounts,
      studioPlan: enStudioPlan,
      studioVideo: enStudioVideo,
      studioUgc: enStudioUgc,
      studioPromote: enStudioPromote,
      studioCampaigns: enStudioCampaigns,
      legal: enLegal,
      studioBrandAi: enStudioBrandAi,
      adminReview: enAdminReview,
      adminUsage: enAdminUsage,
      features: enFeatures,
      landing: enLanding,
      agencylinks: enAgencyLinks,
      wallet: enWallet,
      topup: enTopup,
      launch: enLaunch,
      audiences: enAudiences,
      optimizer: enOptimizer,
      inbox: enInbox,
      weekly: enWeekly,
      tone: enTone,
      delivery: enDelivery,
    },
    ar: {
      common: arCommon,
      studio: arStudio,
      studioSetup: arStudioSetup,
      studioBrand: arStudioBrand,
      admin: arAdmin,
      studioCore: arStudioCore,
      studioWeek: arStudioWeek,
      studioCreate: arStudioCreate,
      studioLibrary: arStudioLibrary,
      studioResults: arStudioResults,
      studioAccounts: arStudioAccounts,
      studioPlan: arStudioPlan,
      studioVideo: arStudioVideo,
      studioUgc: arStudioUgc,
      studioPromote: arStudioPromote,
      studioCampaigns: arStudioCampaigns,
      legal: arLegal,
      studioBrandAi: arStudioBrandAi,
      adminReview: arAdminReview,
      adminUsage: arAdminUsage,
      features: arFeatures,
      landing: arLanding,
      agencylinks: arAgencyLinks,
      wallet: arWallet,
      topup: arTopup,
      launch: arLaunch,
      audiences: arAudiences,
      optimizer: arOptimizer,
      inbox: arInbox,
      weekly: arWeekly,
      tone: arTone,
      delivery: arDelivery,
    },
  },
  lng: initial,
  fallbackLng: "en",
  ns: [
    "common",
    "studio",
    "studioSetup",
    "studioBrand",
    "studioCore",
    "admin",
    "studioWeek",
    "studioCreate",
    "studioLibrary",
    "studioResults",
    "studioAccounts",
    "studioPlan",
    "studioVideo",
    "studioUgc",
    "studioPromote",
    "studioCampaigns",
    "legal",
    "studioBrandAi",
    "adminReview",
    "adminUsage",
    "features",
    "landing",
    "agencylinks",
    "wallet",
    "topup",
    "launch",
    "audiences",
    "optimizer",
    "inbox",
    "weekly",
    "tone",
    "delivery",
  ],
  defaultNS: "common",
  interpolation: { escapeValue: false },
  returnNull: false,
});

export function setLanguage(lang: Language) {
  try {
    localStorage.setItem(LANG_KEY, lang);
  } catch {
    // storage unavailable (private mode) — language still applies for this session
  }
  applyDocumentLanguage(lang);
  void i18n.changeLanguage(lang);
}

export default i18n;
