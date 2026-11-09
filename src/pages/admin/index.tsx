import { lazy } from "react";
import { Route, Routes } from "react-router-dom";

const Customers = lazy(() => import("./Customers"));
const Plans = lazy(() => import("./Plans"));

const Review = lazy(() => import("./Review"));
const Usage = lazy(() => import("./Usage"));

// Every admin page is a route here, under /admin.
const AdminRoutes = () => (
  <Routes>
    <Route index element={<Customers />} />
    <Route path="plans" element={<Plans />} />
    <Route path="review" element={<Review />} />
    <Route path="usage" element={<Usage />} />
  </Routes>
);

export default AdminRoutes;
